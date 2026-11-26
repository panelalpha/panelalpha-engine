<?php

namespace Tests\Integration\System\Project\Dind\Strategy;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Dind\DindImageStore;
use App\Lib\Deploy\Engine\BuildMemory;
use App\Lib\Deploy\Engine\ContainerEngine;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Engine\HostBuilder;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use App\Lib\Deploy\Platform\Serve\MissingStartFileException;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\StageScript;
use App\Lib\Deploy\Telemetry\DeployReport;
use App\Models\User;
use App\System;
use App\System\Filesystem as SystemFilesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\HostCompile;
use App\System\Project\Dind\InnerDocker;
use App\System\Project\Dind\Networking;
use App\System\Project\Dind\ProjectEnvironment;
use App\System\Project\Dind\ProjectFiles;
use App\System\Project\Dind\ShellOperations;
use App\System\Project\Dind\Strategy\FrameworkStrategy;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A host build from detection to its serving side: the prepare writes the predicted compose, one build runs, and what it
 * wrote decides what is served. A Next.js build that exported was served by a second recipe after a second build; a
 * SvelteKit build whose adapter-node detection read as adapter-static was served by nginx with no page to serve.
 */
class HostBuildServingTest extends TestCase
{
    use StrategyHarness;

    /** @var list<list<string>> the host builds run, by argv */
    private array $builds = [];

    /** @var array<string, string> what the fake build writes, relative to the checkout */
    private array $writes = [];

    /** @var list<string> each time the site was routed again after the build */
    private array $routed = [];

    private int $envFilesCreated = 0;

    /** @var array<string, mixed> the project's details, its settings among them */
    private array $details = ['UID' => 1001, 'GID' => 1001];

    private string $home = '';

    /** The checkout sits at ~/project, the only place a host build runs in. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHarness();
        $this->home = $this->dir;
        $this->dir = $this->home.'/project';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->tearDownHarness();
        exec('rm -rf '.escapeshellarg($this->home));
        parent::tearDown();
    }

    public function test_a_next_build_that_exported_is_served_as_pages_with_no_second_build(): void
    {
        $this->source('package.json', '{"name":"site","dependencies":{"next":"^15.0.0","react":"^19.0.0","react-dom":"^19.0.0"},"scripts":{"build":"next build","start":"next start"}}');
        $this->source('package-lock.json', '{}');
        $this->source('next.config.mjs', "const output = process.env.STATIC ? 'export' : undefined;\nexport default { output };\n");
        $this->writes = ['.next/BUILD_ID' => 'abc', 'out/index.html' => '<title>site</title>'];

        $decision = DetectProjectStrategy::detect($this->dir);
        $this->assertSame(['nextjs', 'node'], [$decision['platform'], $decision['runtime']], 'detection reads no export');

        $plan = $this->deploy($decision);

        $this->assertCount(1, $this->builds);
        $this->assertSame(['nginx', 'out', ServePlan::SITE_NEXT_EXPORT], [$plan->runtime, $plan->root, $plan->site]);
        $served = $this->snapshotAfterTheBuild();
        $this->assertStringContainsString('write {dir}/'.NginxConfig::FILENAME." chown=1001:1001 mode=644\n".NginxConfig::nextExport(), $served);
        $this->assertStringContainsString('image: \'nginx:alpine\'', $served);
        $this->assertStringContainsString("- '8080:80'", $served);
        $this->assertSame(['detectAndCreateProxyRules'], $this->routed, 'the site follows the export from 3000 to 8080');
        $this->assertStringContainsString("- './out:/usr/share/nginx/html:ro'", $served);
        $this->assertDoesNotMatchRegularExpression('/\] entrypoint\n/', $served);
        $this->assertContains('Serving out/ as a static site: the build wrote out/index.html, a static export', $this->loggedLines());
    }

    public function test_a_sveltekit_build_that_wrote_a_node_server_runs_on_node_though_static_was_predicted(): void
    {
        $this->source('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"node scripts/build.js"}}');
        $this->source('package-lock.json', '{}');
        $this->source('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter() } };\n");
        $this->writes = ['build/index.js' => 'import "./handler.js";', 'build/handler.js' => ''];

        $decision = DetectProjectStrategy::detect($this->dir);
        $this->assertSame(['sveltekit', 'nginx'], [$decision['platform'], $decision['runtime']], 'detection reads adapter-static');

        $plan = $this->deploy($decision);

        $this->assertCount(1, $this->builds);
        $this->assertSame(['node', 'build'], [$plan->runtime, $plan->root]);
        $served = $this->snapshotAfterTheBuild();
        $this->assertStringNotContainsString(NginxConfig::FILENAME, $served);
        $this->assertMatchesRegularExpression('/\] entrypoint\n/', $served);
        $this->assertStringContainsString("- '3000:3000'", $served);
        $this->assertSame(['detectAndCreateProxyRules'], $this->routed, 'the site follows the server from 8080 to 3000');
        $this->assertSame(1, $this->envFilesCreated, 'the predicted nginx loads no .env, so none was made; the server\'s compose requires one');
        $this->assertStringContainsString('/app/'.StageScript::FILENAME, $served);
        $this->assertContains('Running node build/index.js: the build wrote build/index.js, a Node server', $this->loggedLines());
    }

    public function test_a_sveltekit_build_predicted_static_that_ran_on_node_closes_with_a_serve_mode_correction_in_its_report(): void
    {
        $this->source('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"node scripts/build.js"}}');
        $this->source('package-lock.json', '{}');
        $this->source('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter() } };\n");
        $this->writes = ['build/index.js' => 'import "./handler.js";', 'build/handler.js' => ''];
        $decision = $this->planned();

        $this->deploy($decision);
        $report = $this->closedReport(DeployLogger::STATUS_SUCCESS);

        $this->assertSame([
            ['kind' => 'serve_mode', 'planned' => 'spa', 'actual' => 'process'],
            ['kind' => 'start_command', 'planned' => 'none', 'actual' => 'node build/index.js'],
            ['kind' => 'port', 'planned' => ServePlan::NGINX_PORT, 'actual' => ServePlan::NODE_PORT],
        ], $report['plan_corrections']);
        $this->assertSame('node build/index.js', $this->latestPlan()['actual']['start_command']);
        $this->assertContains('Plan said a single-page app in build/, the build wrote a Node server: running node build/index.js', $this->loggedLines());
    }

    public function test_an_astro_site_built_as_predicted_closes_with_no_correction(): void
    {
        $this->source('package.json', '{"name":"site","type":"module","dependencies":{"astro":"^5.0.0"},"scripts":{"build":"astro build"}}');
        $this->source('package-lock.json', '{}');
        $this->source('astro.config.mjs', "export default {};\n");
        $this->writes = ['dist/index.html' => '<title>site</title>', 'dist/about/index.html' => '<title>about</title>'];
        $decision = $this->planned();

        $this->deploy($decision);
        $report = $this->closedReport(DeployLogger::STATUS_SUCCESS);

        $this->assertSame([], $report['plan_corrections']);
        $plan = $this->latestPlan();
        $this->assertSame($plan['planned'], $plan['actual']);
        $this->assertSame([DeploySpec::SERVE_STATIC, 'dist', ServePlan::predictedPort($decision)], [$plan['actual']['serve_mode'], $plan['actual']['output_dir'], $plan['actual']['port']]);
    }

    public function test_a_serve_setting_the_project_made_before_the_build_is_its_plan_not_a_correction(): void
    {
        $this->details[ServeOverride::KEY] = ServeOverride::SERVER;
        $this->source('package.json', '{"name":"site","private":true,"scripts":{"build":"vite build","start":"node server.js"},"devDependencies":{"vite":"^5.0.0"}}');
        $this->source('package-lock.json', '{}');
        $this->source('index.html', '<!doctype html>');
        $this->source('server.js', 'require("http").createServer().listen(3000);');
        $this->writes = ['dist/index.html' => '<title>site</title>'];
        $decision = $this->planned();

        $plan = $this->deploy($decision);
        $report = $this->closedReport(DeployLogger::STATUS_SUCCESS);

        $this->assertFalse($plan->isStatic(), 'the setting runs the start command though the build wrote a site');
        $this->assertSame(['detectAndCreateProxyRules'], $this->routed, 'the prepare published the predicted site on 8080');
        $this->assertSame([], $report['plan_corrections']);
        $this->assertSame([DeploySpec::SERVE_PROCESS, 'npm start', ServePlan::NODE_PORT], [
            $this->latestPlan()['planned']['serve_mode'], $this->latestPlan()['planned']['start_command'], $this->latestPlan()['planned']['port'],
        ]);
    }

    public function test_a_vite_build_that_renders_on_the_server_corrects_its_serve_mode_start_command_and_port(): void
    {
        $this->source('package.json', '{"name":"ssr","private":true,"type":"module","scripts":{"build":"vite build && vite build --ssr src/entry-server.js --outDir dist/server","start":"node server.js"},"devDependencies":{"vite":"^5.0.0"}}');
        $this->source('package-lock.json', '{}');
        $this->source('index.html', '<!doctype html>');
        $this->source('server.js', 'import "./dist/server/entry-server.js";');
        $this->writes = ['dist/index.html' => '<title>ssr</title>', 'dist/server/entry-server.js' => 'export {};'];
        $this->planned();

        $plan = $this->deploy(DetectProjectStrategy::detect($this->dir));
        $report = $this->closedReport(DeployLogger::STATUS_SUCCESS);

        $this->assertFalse($plan->isStatic());
        $this->assertSame([
            ['kind' => 'serve_mode', 'planned' => 'spa', 'actual' => 'process'],
            ['kind' => 'start_command', 'planned' => 'none', 'actual' => 'npm start'],
            ['kind' => 'port', 'planned' => ServePlan::NGINX_PORT, 'actual' => ServePlan::NODE_PORT],
        ], $report['plan_corrections']);
    }

    public function test_a_next_build_planned_as_a_server_that_exported_corrects_the_port_it_was_moved_to(): void
    {
        $this->source('package.json', '{"name":"site","dependencies":{"next":"^15.0.0","react":"^19.0.0","react-dom":"^19.0.0"},"scripts":{"build":"next build","start":"next start"}}');
        $this->source('package-lock.json', '{}');
        $this->source('next.config.mjs', "const output = process.env.STATIC ? 'export' : undefined;\nexport default { output };\n");
        $this->writes = ['.next/BUILD_ID' => 'abc', 'out/index.html' => '<title>site</title>'];
        $decision = $this->planned();

        $this->deploy($decision);
        $report = $this->closedReport(DeployLogger::STATUS_SUCCESS);

        $this->assertSame(['detectAndCreateProxyRules'], $this->routed);
        $this->assertSame([
            ['kind' => 'serve_mode', 'planned' => 'process', 'actual' => 'static'],
            ['kind' => 'output_dir', 'planned' => 'none', 'actual' => 'out'],
            ['kind' => 'port', 'planned' => ServePlan::NODE_PORT, 'actual' => ServePlan::NGINX_PORT],
        ], $report['plan_corrections']);
        $this->assertContains('Plan said port 3000, the application listens on 8080', $this->loggedLines());
    }

    public function test_a_build_that_left_out_the_file_its_start_runs_fails_with_its_plan_in_the_report(): void
    {
        $this->source('package.json', '{"name":"api","dependencies":{"@nestjs/core":"^10.0.0","@nestjs/common":"^10.0.0"},"scripts":{"build":"nest build","start":"node dist/main"}}');
        $this->source('package-lock.json', '{}');
        $this->source('nest-cli.json', '{}');
        $decision = $this->planned();
        $this->assertSame('nestjs', $decision['strategy']);

        $missing = '';
        try {
            $this->deploy($decision);
        } catch (MissingStartFileException $e) {
            $missing = $e->getMessage();
        }
        $report = $this->closedReport(DeployLogger::STATUS_FAILED, $missing);

        $this->assertStringContainsString('dist/main.js is missing', $missing);
        $this->assertSame([], $report['plan_corrections']);
        $this->assertSame(DeploySpec::SERVE_PROCESS, $this->latestPlan()['planned']['serve_mode']);
    }

    public function test_a_build_served_as_predicted_stays_on_the_predicted_port(): void
    {
        $this->source('package.json', '{"name":"site","private":true,"scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');
        $this->source('package-lock.json', '{}');
        $this->source('index.html', '<!doctype html>');
        $this->writes = ['dist/index.html' => '<title>site</title>'];

        $this->deploy(DetectProjectStrategy::detect($this->dir));

        $this->assertStringContainsString("- '8080:80'", $this->snapshotAfterTheBuild());
        $this->assertSame([], $this->routed);
        $this->assertSame(0, $this->envFilesCreated);
    }

    /**
     * The prepare's compose, the build, then the serving side from what it wrote.
     *
     * @param  array<string, mixed>  $decision
     */
    private function deploy(array $decision): ServePlan
    {
        $networking = $this->createStub(Networking::class);
        $networking->method('detectAndCreateProxyRules')->willReturnCallback(function (): void {
            $this->routed[] = 'detectAndCreateProxyRules';
        });
        $environment = $this->createStub(ProjectEnvironment::class);
        $environment->method('createMissingComposeEnvFiles')->willReturnCallback(function (): void {
            $this->envFilesCreated++;
        });
        $framework = new FrameworkStrategy($this->harnessDind(['UID' => 1001, 'GID' => 1001], null, true, networking: $networking, environment: $environment));
        $framework->apply($decision, $this->dir, '1001:1001');
        $this->events[] = '== build';
        $plan = $this->hostCompile()->run();
        $this->assertInstanceOf(ServePlan::class, $plan);
        $framework->serveBuilt($plan);

        return $plan;
    }

    /**
     * Detection's decision over the checkout, planned as the prepare plans it, with the project's settings.
     *
     * @return array<string, mixed>
     */
    private function planned(): array
    {
        $decision = DetectProjectStrategy::detect($this->dir);
        DeployOutcome::of($this->logger)?->prepared(ServeOverride::withSettingsOf($this->projectModel(), $decision), $this->dir, null);

        return $decision;
    }

    /** @return array<string, mixed> */
    private function latestPlan(): array
    {
        return (DeployLogger::readLatestFor($this->username) ?? [])['plan'] ?? [];
    }

    /**
     * The deploy closed as $status, and the report monitoring would get for it.
     *
     * @return array<string, mixed>
     */
    private function closedReport(string $status, ?string $error = null): array
    {
        $this->logger?->finish($status, $error);

        return DeployReport::build([
            'id' => 'r1', 'occurred_at' => time(), 'tier' => DeployReport::TIER_LOG, 'install_id' => 'install', 'details' => [],
            'outcome' => $status === DeployLogger::STATUS_SUCCESS ? DeployReport::OUTCOME_SUCCESS : DeployReport::OUTCOME_FAILED,
            'username' => $this->username, 'latest' => DeployLogger::readLatestFor($this->username) ?? [], 'error' => $error,
        ]);
    }

    private function projectModel(): User
    {
        $model = new User;
        $model->username = $this->username;
        $model->details = $this->details;

        return $model;
    }

    private function snapshotAfterTheBuild(): string
    {
        $events = array_slice($this->events, (int) array_search('== build', $this->events, true) + 1);

        return str_replace($this->dir, '{dir}', implode("\n\n", $events));
    }

    /** @return list<string> */
    private function loggedLines(): array
    {
        return array_map(static fn (array $entry): string => (string) $entry['msg'], $this->logger?->entries() ?? []);
    }

    /** A file the repository ships, dated before any build. */
    private function source(string $relative, string $contents): void
    {
        $this->putFile($relative, $contents);
        touch($this->dir.'/'.$relative, time() - 3600);
    }

    private function hostCompile(): HostCompile
    {
        $system = new class($this->dir, $this->writes, $this->builds) extends System
        {
            /**
             * @param  array<string, string>  $writes
             * @param  list<list<string>>  $builds
             */
            public function __construct(private string $dir, private array $writes, private array &$builds) {}

            public function filesystem(): SystemFilesystem
            {
                return new class($this) extends SystemFilesystem
                {
                    public function fileExists(string $path): bool
                    {
                        return is_file($path);
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path) || str_ends_with($path, '/node_modules');
                    }

                    public function fileGetContents(string $path): string
                    {
                        return (string) @file_get_contents($path);
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcessWithCallbacks(
                string|array $cmd,
                array $env = [],
                int $timeout = 600,
                ?callable $onStart = null,
                ?callable $onOutput = null,
                ?StepWatchdog $watchdog = null,
            ): Process {
                return $this->runProcess($cmd, $env, $timeout);
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->builds[] = array_values((array) $cmd);
                foreach ($this->writes as $relative => $contents) {
                    @mkdir(dirname($this->dir.'/'.$relative), 0777, true);
                    file_put_contents($this->dir.'/'.$relative, $contents);
                }
                $process = new Process(['true']);
                $process->run();

                return $process;
            }
        };

        $model = $this->projectModel();
        $builder = $this->createStub(HostBuilder::class);
        $builder->method('prepareCacheArgv')->willReturn(['prepare-cache']);
        $builder->method('nodeBuildArgv')->willReturn(['node-build']);
        $builder->method('memoryLimitMb')->willReturn(2048);
        $builder->method('memoryOrigin')->willReturn(new BuildMemory('2g'));
        $engine = $this->createStub(ContainerEngine::class);
        $engine->method('hostBuilder')->willReturn($builder);
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('imageStore')->willReturn(new DindImageStore);
        $logger = $this->logger;

        $dind = $this->createStub(Dind::class);
        $dind->method('username')->willReturn($this->username);
        $dind->method('userModel')->willReturn($model);
        $dind->method('system')->willReturn($system);
        $dind->method('userAppDirPath')->willReturn($this->dir);
        $dind->method('engine')->willReturn($engine);
        $dind->method('engineAccount')->willReturn(new EngineAccount($this->username, $this->home, '1001:1001'));
        $dind->method('innerDocker')->willReturn($inner);
        $dind->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('projectTree')->willReturnCallback(fn (): ProjectFiles => new ProjectFiles($dind));

        return new HostCompile($dind);
    }
}
