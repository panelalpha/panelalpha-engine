<?php

namespace Tests\Integration\Deploy\Plan;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Plan\PlannedPortSource;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Telemetry\DeployReport;
use App\Lib\Deploy\Telemetry\HostFacts;
use App\Lib\Deploy\Telemetry\Spool;
use App\Lib\Deploy\Telemetry\Telemetry;
use App\Lib\Deploy\Workload\AppWorkload;
use App\Lib\Deploy\Workload\WorkloadDecision;
use App\Models\Setting;
use App\System\Services\Webserver;
use ReflectionProperty;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingRunner;
use Tests\TestCase;

/**
 * A deploy's plan from its first prepare to its close: the outcome the steps record, the log line, the latest.json
 * block, the report field and one signal per correction of a deploy that serves.
 */
class PlanSettlementTest extends TestCase
{
    use InMemoryDatabase;

    private const INSTALL_ID = 'ffffffffffffffffffffffffffffffff';

    private string $root = '';

    private string $username = '';

    private ?DeployLogger $logger = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-plan-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/outbox', 0777, true);
        mkdir($this->root.'/project', 0777, true);
        file_put_contents($this->root.'/install-id', self::INSTALL_ID);
        $this->username = 'pl'.bin2hex(random_bytes(4));
        config([
            'telemetry.enabled' => true,
            'telemetry.tier' => 2,
            'telemetry.spool_dir' => $this->root.'/outbox',
            'telemetry.pin_file' => $this->root.'/install-id',
            'telemetry.source_bundle.mode' => 'off',
            'monitoring.url' => 'https://monitoring.test',
            'telemetry.reports_path' => '/api/v1/events',
        ]);
        Telemetry::resetCache();
        (new ReflectionProperty(Telemetry::class, 'spool'))->setValue(null, new Spool($this->root.'/outbox', new RecordingRunner));
        (new ReflectionProperty(HostFacts::class, 'dockerInfo'))->setValue(null, []);
        (new ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, 'nginx');
        $this->makeUser($this->username, ['template' => 'dind', 'deploy_strategy' => 'sveltekit', 'deploy_runtime' => 'nginx', 'deploy_source' => 'git']);
        $this->logger = DeployLogger::start($this->username);
        $this->logger->stage(DeployLogger::STAGE_RUNNING);
    }

    protected function tearDown(): void
    {
        $this->logger = null;
        gc_collect_cycles();
        DeployLogger::deleteUserLogs($this->username);
        exec('rm -rf '.escapeshellarg($this->root));
        Telemetry::resetCache();
        Setting::clearRuntimeSettings();
        (new ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        parent::tearDown();
    }

    public function test_a_deploy_as_planned_closes_with_an_empty_correction_list_and_no_signal(): void
    {
        $this->prepareSvelteKit();

        $this->finish(DeployLogger::STATUS_SUCCESS);

        $plan = $this->latest()['plan'];
        $this->assertSame([], $plan['corrections']);
        $this->assertSame('spa', $plan['planned']['serve_mode']);
        $this->assertSame([], $this->signals());
        $this->assertSame([], $this->deployReport()['plan_corrections']);
    }

    public function test_every_correction_is_a_log_line_a_report_entry_and_a_signal_grouped_by_recipe_and_change(): void
    {
        $decision = $this->prepareSvelteKit();
        $served = ServePlan::node('build', 'node build/index.js', 'the build wrote build/index.js, a Node server');
        DeployOutcome::of($this->logger)?->served($served, $served->applyTo($decision), $served->port($decision));
        DeployOutcome::of($this->logger)?->listensOn(5173);

        $this->finish(DeployLogger::STATUS_SUCCESS);

        $corrections = [
            ['kind' => 'serve_mode', 'planned' => 'spa', 'actual' => 'process'],
            ['kind' => 'start_command', 'planned' => 'none', 'actual' => 'node build/index.js'],
            ['kind' => 'port', 'planned' => 8080, 'actual' => 5173],
        ];
        $this->assertSame($corrections, $this->latest()['plan']['corrections']);
        $this->assertSame($corrections, $this->deployReport()['plan_corrections']);
        $this->assertContains('Plan said a single-page app in build/, the build wrote a Node server: running node build/index.js', $this->lines());
        $this->assertContains('Plan said port 8080, the application listens on 5173', $this->lines());
        $signals = $this->signals();
        $this->assertSame(['plan-serve-mode', 'plan-start-command', 'plan-port'], array_column(array_column($signals, 'failure'), 'rule'));
        $this->assertSame('sveltekit serve_mode spa → process', $signals[0]['failure']['signature']);
        $this->assertSame('spa → process (recipe sveltekit)', $signals[0]['failure']['message']);
        $this->assertSame('sveltekit start_command none → node build/index.js', $signals[1]['failure']['signature']);
        $this->assertSame(DeployReport::OUTCOME_RECOVERED, $signals[2]['outcome']);
        $this->assertSame('sveltekit port recipe-default → other', $signals[2]['failure']['signature']);
        $this->assertSame('8080 → 5173 (recipe sveltekit)', $signals[2]['failure']['message']);
    }

    public function test_a_port_correction_is_grouped_by_where_the_planned_port_came_from_not_by_its_digits(): void
    {
        $this->writeProject('docker-compose.yml', "services:\n  web:\n    image: nginx:alpine\n    ports:\n      - '5173:5173'\n");
        DeployOutcome::of($this->logger)?->prepared(DetectProjectStrategy::detect($this->root.'/project'), $this->root.'/project', null);
        DeployOutcome::of($this->logger)?->listensOn(8000);
        $this->finish(DeployLogger::STATUS_SUCCESS);
        $compose = $this->signals()[0]['failure'];

        $this->assertSame(['plan-port', 'compose port detected → other', '5173 → 8000 (recipe compose)'], [$compose['rule'], $compose['signature'], $compose['message']]);
        $declared = 'sveltekit port '.PlannedPortSource::DECLARED.' → '.PlannedPortSource::MOVED;
        $this->assertNotSame(preg_replace('/\d+/', 'N', $compose['signature']), preg_replace('/\d+/', 'N', $declared));
    }

    public function test_a_fallbacks_prepare_keeps_the_first_plan_and_restarts_the_outcome_from_its_own_decision(): void
    {
        $this->prepareSvelteKit();
        file_put_contents($this->root.'/project/svelte.config.js', "import adapter from '@sveltejs/adapter-node';\nexport default { kit: { adapter: adapter() } };\n");
        $this->writeProject('package.json', '{"name":"app","type":"module","dependencies":{"@sveltejs/adapter-node":"^5.0.0"},"devDependencies":{"@sveltejs/kit":"^2.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"vite build"}}');
        DeployOutcome::of($this->logger)?->prepared(DetectProjectStrategy::detect($this->root.'/project'), $this->root.'/project', null);

        $this->finish(DeployLogger::STATUS_SUCCESS);

        $plan = $this->latest()['plan'];
        $this->assertSame(['spa', 'process'], [$plan['planned']['serve_mode'], $plan['actual']['serve_mode']]);
    }

    public function test_a_deploy_that_fell_back_to_another_recipe_corrects_the_recipe_and_its_build_path(): void
    {
        $this->prepareSvelteKit();
        DeployOutcome::of($this->logger)?->prepared(DetectProjectStrategy::detect($this->root.'/project', null, 'node'), $this->root.'/project', null);

        $this->finish(DeployLogger::STATUS_SUCCESS);

        $corrections = array_column($this->latest()['plan']['corrections'], null, 'kind');
        $this->assertSame(['sveltekit', 'node'], [$corrections['recipe']['planned'], $corrections['recipe']['actual']]);
        $this->assertSame(['host', 'image'], [$corrections['build_path']['planned'], $corrections['build_path']['actual']]);
        $this->assertContains('Plan said recipe sveltekit, deployed with node after it failed', $this->lines());
        $this->assertContains('plan-recipe', array_column(array_column($this->signals(), 'failure'), 'rule'));
    }

    public function test_a_failed_deploy_reports_its_corrections_but_signals_none(): void
    {
        $this->prepareSvelteKit();
        DeployOutcome::of($this->logger)?->listensOn(5173);

        $this->finish(DeployLogger::STATUS_FAILED, 'it broke');

        $this->assertSame([['kind' => 'port', 'planned' => 8080, 'actual' => 5173]], $this->latest()['plan']['corrections']);
        $this->assertSame([], $this->signals());
    }

    public function test_the_routed_port_fills_the_plan_on_the_first_prepare_and_only_the_outcome_after_it(): void
    {
        $outcome = DeployOutcome::of($this->logger);
        $outcome?->prepared(['strategy' => 'compose', 'runtime' => 'compose'], $this->root.'/project', null);
        $outcome?->routed(8080);
        $outcome?->prepared(['strategy' => 'compose', 'runtime' => 'compose'], $this->root.'/project', null);
        $outcome?->routed(9000);

        $recorded = $outcome?->read();
        $this->assertSame([8080, 9000, 2], [$recorded['planned']->port ?? null, $recorded['actual']->port ?? null, $recorded['prepares'] ?? null]);
    }

    public function test_an_outcome_recorded_under_another_deploy_is_not_this_ones(): void
    {
        $this->prepareSvelteKit();
        $other = DeployLogger::forDeploy($this->username, 'another-deploy');
        DeployOutcome::of($other)?->listensOn(9999);

        $this->assertNull(DeployOutcome::of($other)?->read());
        $this->assertSame(ServePlan::NGINX_PORT, DeployOutcome::of($this->logger)?->read()['actual']->port);
    }

    public function test_below_the_log_tier_a_signal_masks_the_projects_own_names(): void
    {
        config(['telemetry.tier' => DeployReport::TIER_METADATA]);
        Telemetry::resetCache();
        $decision = $this->prepareSvelteKit();
        $served = ServePlan::staticSite('dist', 'the build wrote dist/index.html');
        DeployOutcome::of($this->logger)?->served($served, $served->applyTo($decision), $served->port($decision));

        $this->finish(DeployLogger::STATUS_SUCCESS);

        $signals = $this->signals();
        $this->assertSame('plan-output-dir', $signals[0]['failure']['rule']);
        $this->assertSame('sveltekit output_dir *** → ***', $signals[0]['failure']['signature']);
    }

    public function test_a_worker_plans_no_serving_and_no_port_and_closes_as_planned_whatever_port_a_step_names(): void
    {
        $outcome = DeployOutcome::of($this->logger);
        $outcome?->prepared($this->nodeWorkerDecision(), $this->root.'/project', null, WorkloadDecision::resolve('worker', null, null));
        $outcome?->routed(3000);
        $outcome?->listensOn(8080);

        $this->finish(DeployLogger::STATUS_SUCCESS);

        $plan = $this->latest()['plan'];
        $this->assertSame([], $plan['corrections']);
        $this->assertSame(
            ['worker', ['app'], null, null, null, 'node worker.js'],
            [$plan['planned']['workload'], $plan['planned']['worker_services'], $plan['planned']['serve_mode'], $plan['planned']['output_dir'], $plan['planned']['port'], $plan['planned']['start_command']]
        );
        $this->assertSame([null, 'worker'], [$plan['actual']['port'], $plan['actual']['workload']]);
        $this->assertSame([], $this->signals());
        $this->assertSame([], $this->deployReport()['plan_corrections']);
    }

    public function test_a_failed_switch_to_a_worker_run_again_as_the_website_reports_the_workload_but_signals_nothing(): void
    {
        $outcome = DeployOutcome::of($this->logger);
        $outcome?->prepared($this->nodeWorkerDecision(), $this->root.'/project', null, WorkloadDecision::resolve('worker', null, null));
        $outcome?->ranAs('web', [], 3000);

        $this->finish(DeployLogger::STATUS_FAILED, 'The worker did not stay running');

        $workload = [['kind' => 'workload', 'planned' => 'worker', 'actual' => 'web']];
        $this->assertSame($workload, $this->latest()['plan']['corrections']);
        $this->assertSame($workload, $this->deployReport()['plan_corrections']);
        $this->assertContains('Plan said run as a worker, the previous version runs again as a web project', $this->lines());
        $this->assertSame([null, 3000], [$this->latest()['plan']['planned']['port'], $this->latest()['plan']['actual']['port']]);
        $this->assertSame([], $this->signals());
    }

    public function test_a_failed_switch_to_a_website_run_again_as_the_worker_corrects_only_the_workload(): void
    {
        $outcome = DeployOutcome::of($this->logger);
        $outcome?->prepared($this->nodeWorkerDecision(), $this->root.'/project', null, WorkloadDecision::resolve('web', null, null));
        $outcome?->ranAs('worker', ['app'], null);

        $this->finish(DeployLogger::STATUS_FAILED, 'The new version, run as a web project, is not serving');

        $plan = $this->latest()['plan'];
        $this->assertSame([['kind' => 'workload', 'planned' => 'web', 'actual' => 'worker']], $plan['corrections']);
        $this->assertSame([3000, null], [$plan['planned']['port'], $plan['actual']['port']]);
    }

    public function test_a_compose_web_project_plans_the_services_its_app_config_marks_workers(): void
    {
        $compose = ['services' => ['web' => ['image' => 'nginx', 'ports' => ['8080:80']], 'queue' => ['image' => 'node:22']]];
        $workload = WorkloadDecision::resolve(null, AppWorkload::read(['services' => ['queue' => ['workload' => 'worker']]], 'panelalpha.yaml'), $compose);

        DeployOutcome::of($this->logger)?->prepared(['strategy' => 'compose', 'runtime' => 'compose', 'port_hint' => 8080], $this->root.'/project', null, $workload);

        $planned = DeployOutcome::of($this->logger)?->read()['planned'];
        $this->assertSame(['web', ['queue'], 8080], [$planned?->workload, $planned?->workerServices, $planned?->port]);
    }

    /** @return array<string, mixed> */
    private function nodeWorkerDecision(): array
    {
        return ['strategy' => 'express', 'platform' => 'express', 'runtime' => 'node', 'port_hint' => 3000, 'start_command' => 'node worker.js'];
    }

    /** @return array<string, mixed> */
    private function prepareSvelteKit(): array
    {
        $this->writeProject('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"vite build"}}');
        $this->writeProject('package-lock.json', '{}');
        $this->writeProject('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter({ fallback: '200.html' }) } };\n");
        $decision = DetectProjectStrategy::detect($this->root.'/project');
        DeployOutcome::of($this->logger)?->prepared($decision, $this->root.'/project', null);

        return $decision;
    }

    private function writeProject(string $relative, string $contents): void
    {
        file_put_contents($this->root.'/project/'.$relative, $contents);
    }

    private function finish(string $status, ?string $error = null): void
    {
        $this->logger?->finish($status, $error);
    }

    /** @return array<string, mixed> */
    private function latest(): array
    {
        return DeployLogger::readLatestFor($this->username) ?? [];
    }

    /** @return list<string> */
    private function lines(): array
    {
        return array_map(static fn (array $entry): string => (string) $entry['msg'], $this->logger?->entries() ?? []);
    }

    /** @return list<array<string, mixed>> */
    private function spooled(): array
    {
        return array_column(Telemetry::spool()->pending(25, PHP_INT_MAX), 'report');
    }

    /** @return list<array<string, mixed>> */
    private function signals(): array
    {
        return array_values(array_filter($this->spooled(), static fn (array $report): bool => $report['outcome'] === DeployReport::OUTCOME_RECOVERED));
    }

    /** @return array<string, mixed> */
    private function deployReport(): array
    {
        $reports = array_values(array_filter($this->spooled(), static fn (array $report): bool => $report['outcome'] !== DeployReport::OUTCOME_RECOVERED));

        return $reports[0] ?? [];
    }
}
