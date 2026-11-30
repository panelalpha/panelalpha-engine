<?php

namespace Tests\Unit\Deploy\Telemetry;

use App\System\Project\Dind\AppHealth;
use App\Lib\Deploy\Telemetry\DeployReport;
use App\Lib\Deploy\Telemetry\Telemetry;
use PHPUnit\Framework\TestCase;

/**
 * A periodic health finding, as it leaves the engine.
 *
 * The thing worth asserting is that it is not an install. An application that
 * deployed successfully six hours ago and is now serving the engine's own
 * placeholder has not failed to install — it installed, and then stopped
 * serving — so reporting it under `project.install.` would land it in every
 * query that counts installs and would make the failure rate a number about
 * something else.
 */
class HealthTelemetryTest extends TestCase
{
    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function report(array $details, string $kind = Telemetry::KIND_HEALTH): array
    {
        $report = DeployReport::build([
            'id' => '01J000000000000000000000',
            'occurred_at' => 1757000000,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => 'shop',
            'latest' => [],
            'details' => $details,
            'error' => '',
            'signal' => 'health-placeholder',
        ]);
        $report['kind'] = $kind;

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function details(): array
    {
        return [
            'deploy_strategy' => 'static',
            'deploy_runtime' => 'nginx',
            AppHealth::DETAIL_CHECKED => true,
            AppHealth::DETAIL_HEALTHY => true,
            AppHealth::DETAIL_SERVING => 'placeholder',
            AppHealth::DETAIL_CHECKS => [
                ['id' => 'not-placeholder', 'severity' => 'error', 'message' => 'Serving our own page.'],
                ['id' => 'no-welcome-page', 'severity' => 'warning', 'message' => 'Still the welcome page.'],
            ],
        ];
    }

    /**
     * The deploy that *first* notices a degraded application must fingerprint
     * on the check, not on the sentence the check produced. The message
     * carries the explainer's project-specific detail -- which index.php was
     * found where -- so signing on it gave the same failing check as many
     * fingerprints as there were project layouts.
     */
    public function test_a_partial_from_a_failing_check_is_signed_by_the_check(): void
    {
        $details = $this->details();

        $report = DeployReport::build([
            'id' => '01J000000000000000000000',
            'occurred_at' => 1757000000,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => 'shop',
            'latest' => [],
            'details' => $details,
            'error' => 'The front page is missing: / answered 403. There is no index.php in ~/project.',
            'signal' => 'health-placeholder',
        ]);

        $this->assertSame('health-placeholder', $report['failure']['rule']);
        $this->assertSame('health-placeholder', $report['failure']['signature']);
        $this->assertTrue($report['failure']['explained']);

        // The same check on a project whose explainer said something else is
        // the same problem, and must land on the same fingerprint.
        $other = DeployReport::build([
            'id' => '01J000000000000000000001',
            'occurred_at' => 1757000900,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => 'shop',
            'latest' => [],
            'details' => $details,
            'error' => 'The front page is missing: / answered 403. The entry point is public/index.php.',
            'signal' => 'health-placeholder',
        ]);

        $this->assertSame($report['fingerprint'], $other['fingerprint']);
    }

    public function test_a_health_finding_is_not_an_install_event(): void
    {
        $envelope = Telemetry::envelope($this->report($this->details()));

        $this->assertSame(Telemetry::EVENT_HEALTH, $envelope['type']);
        $this->assertStringStartsNotWith('project.install', $envelope['type']);
    }

    public function test_the_same_report_without_the_kind_is_still_a_deploy(): void
    {
        $envelope = Telemetry::envelope($this->report($this->details(), 'deploy'));

        $this->assertSame(Telemetry::EVENT_PARTIAL, $envelope['type']);
    }

    /**
     * `success` marks a failed deploy by the ingest spec, and this deploy did
     * not fail — it succeeded and the application stopped serving afterwards.
     * Carrying the field would answer a question nobody asked here.
     */
    public function test_a_health_finding_carries_no_deploy_success_flag(): void
    {
        $payload = Telemetry::envelope($this->report($this->details()))['payload'];

        $this->assertArrayNotHasKey('success', $payload);
        $this->assertSame('health_check', $payload['software_op']);
        $this->assertSame('placeholder', $payload['serving']);
    }

    /** One error among warnings is an error: an alert binds to the worst. */
    public function test_the_severity_is_the_worst_check_that_failed(): void
    {
        $payload = Telemetry::envelope($this->report($this->details()))['payload'];

        $this->assertSame('error', $payload['severity']);
    }

    public function test_warnings_alone_report_as_a_warning(): void
    {
        $details = $this->details();
        $details[AppHealth::DETAIL_CHECKS] = [
            ['id' => 'no-welcome-page', 'severity' => 'warning', 'message' => 'x'],
        ];

        $payload = Telemetry::envelope($this->report($details))['payload'];

        $this->assertSame('warning', $payload['severity']);
    }

    /**
     * The check ids travel and the messages do not. An id is a stable slug
     * that makes one failure countable across installs; a message names the
     * customer's own files — which page is missing, which host was rejected.
     */
    public function test_the_report_carries_check_ids_and_never_their_messages(): void
    {
        $report = $this->report($this->details());

        $this->assertSame(
            [
                ['id' => 'not-placeholder', 'severity' => 'error'],
                ['id' => 'no-welcome-page', 'severity' => 'warning'],
            ],
            $report['health']['failed']
        );
        $this->assertSame('placeholder', $report['health']['serving']);
        $this->assertStringNotContainsString('Serving our own page', json_encode($report));
    }

    /** An account whose checks all passed carries no `failed` key at all. */
    public function test_a_healthy_account_reports_no_failed_checks(): void
    {
        $details = $this->details();
        $details[AppHealth::DETAIL_SERVING] = 'ok';
        $details[AppHealth::DETAIL_CHECKS] = [];

        $health = $this->report($details)['health'];

        $this->assertArrayNotHasKey('failed', $health);
        $this->assertSame('ok', $health['serving']);
    }

    /**
     * The verdict rides along on ordinary deploy reports too, so the state an
     * install finished in is visible without waiting for the next sweep.
     */
    public function test_a_deploy_report_carries_the_verdict_as_well(): void
    {
        $health = $this->report($this->details(), 'deploy')['health'];

        $this->assertSame('placeholder', $health['serving']);
        $this->assertCount(2, $health['failed']);
    }

    public function test_partial_is_a_reportable_outcome(): void
    {
        $this->assertTrue(DeployReport::isReportable(DeployReport::OUTCOME_PARTIAL));
    }

    /**
     * The domain a visitor types can fail while every port answers inside the
     * container — the reverse proxy serving another customer's site, a vhost
     * that never loaded. `AppHealth::reachability()` has always decided this
     * and nothing carried the verdict out of the account.
     */
    public function test_the_health_block_carries_the_reachability_verdict(): void
    {
        $details = $this->details();
        $details[AppHealth::DETAIL_REACHABLE] = AppHealth::REACH_DIFFERS;

        $this->assertSame(AppHealth::REACH_DIFFERS, $this->report($details)['health']['reachable']);
    }

    public function test_a_probe_that_made_no_reachability_verdict_says_nothing(): void
    {
        $this->assertArrayNotHasKey('reachable', $this->report($this->details())['health']);
    }

    /**
     * A health finding is the one event about an application nobody is
     * watching deploy, so the name it is served under is the first thing a
     * reader wants and the last thing that was there: the customer's own
     * domain as typed, the engine's as it made it.
     */
    public function test_a_health_finding_names_the_application_it_is_about(): void
    {
        $report = DeployReport::build([
            'id' => '01J000000000000000000000',
            'occurred_at' => 1757000000,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => 'shop',
            'latest' => [],
            'details' => $this->details(),
            'error' => '',
            'signal' => 'health-placeholder',
            'domains' => [
                ['domain' => 'store.acme.com', 'primary' => true, 'type' => 'main'],
                ['domain' => 'shop-4f2a.panelalpha.online', 'tunnel' => 'panelalpha'],
            ],
        ]);

        $this->assertSame('store.acme.com', $report['domain']['primary']);
        $this->assertSame('shop-4f2a.panelalpha.online', $report['domain']['names'][1]['domain']);
    }

    /**
     * A Node deploy that answered nowhere (`unknown`) or whose stack nothing runs (`stopped`), failing one check.
     *
     * @return array<string, mixed>
     */
    private function nothingAnswered(string $check, string $message, string $repository = 'shop', string $serving = 'unknown'): array
    {
        return DeployReport::build([
            'id' => '01J000000000000000000000',
            'occurred_at' => 1757000000,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => $repository,
            'latest' => [],
            'details' => [
                'deploy_strategy' => 'node',
                'deploy_runtime' => 'node',
                AppHealth::DETAIL_CHECKED => true,
                AppHealth::DETAIL_HEALTHY => false,
                AppHealth::DETAIL_SERVING => $serving,
                AppHealth::DETAIL_CHECKS => [
                    ['id' => 'no-welcome-page', 'severity' => 'warning', 'message' => 'Still the welcome page.'],
                    ['id' => $check, 'severity' => 'error', 'message' => $message],
                ],
            ],
            'error' => '',
            'signal' => 'health-'.$serving,
        ]);
    }

    /**
     * `health-unknown` says only that nothing answered. Signed by that alone,
     * every Node app that did not come up was one Monitoring problem: a
     * library with no server, a start script calling a missing binary and an
     * app that never listens on its port shared a fingerprint, so the problem
     * was marked fixed when two of its repositories later deployed and came
     * back as a regression with the next unrelated crash.
     */
    public function test_nothing_answering_is_signed_by_the_failing_check_and_how_the_app_exits(): void
    {
        $clean = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, 'The application is restarting, not running. Docker reports app (Restarting (0) 28 seconds ago).');
        $missing = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, 'The application is restarting, not running. Docker reports app (Restarting (127) 28 seconds ago).');
        $crash = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, 'The application is restarting, not running. Docker reports app (Restarting (1) 28 seconds ago).');
        $silent = $this->nothingAnswered('app-port-silent', 'The application is running but does not answer on the port it publishes. app listens on 8081, not on 3000.');

        $this->assertSame('health-unknown', $clean['failure']['rule']);
        $this->assertSame('health-unknown app-restart-looping exits-cleanly', $clean['failure']['signature']);
        $this->assertSame('health-unknown app-restart-looping command-not-runnable', $missing['failure']['signature']);
        $this->assertSame('health-unknown app-restart-looping exits-with-error', $crash['failure']['signature']);
        $this->assertSame('health-unknown app-port-silent', $silent['failure']['signature']);

        $fingerprints = array_map(static fn (array $report): string => $report['fingerprint'], [$clean, $missing, $crash, $silent]);
        $this->assertCount(4, array_unique($fingerprints));
    }

    /**
     * What differs per app -- the service name, how long ago, which port it
     * listens on -- must not split the group again.
     */
    public function test_the_same_check_and_exit_on_another_app_is_the_same_fingerprint(): void
    {
        $one = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, 'Docker reports app (Restarting (1) 28 seconds ago).', 'shop');
        $other = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, 'Docker reports web (Restarting (1) 3 seconds ago), worker (Restarting (1) 9 seconds ago).', 'blog');
        $inspected = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, 'Docker reports web (restarting, last exit 1, restarted 4 times).', 'wiki');

        $this->assertSame($one['fingerprint'], $other['fingerprint']);
        $this->assertSame($one['fingerprint'], $inspected['fingerprint']);

        $silent = $this->nothingAnswered('app-port-silent', 'app listens on 8081, not on 3000.');
        $silentElsewhere = $this->nothingAnswered('app-port-silent', 'app listens on 51234, not on 3000.', 'blog');
        $this->assertSame($silent['fingerprint'], $silentElsewhere['fingerprint']);
    }

    public function test_how_a_crash_loop_exits_is_named_in_words(): void
    {
        $exits = [
            'Docker reports app (Restarting (126) 2 seconds ago).' => 'command-not-runnable',
            'Docker reports app (Restarting (137) 2 seconds ago).' => 'killed',
            'Docker reports app (Restarting (143) 2 seconds ago).' => 'stopped-by-signal',
            'Docker reports app (restarting, last exit 0, restarted 1 time).' => 'exits-cleanly',
            'Docker reports app (Exited (2) 4 seconds ago).' => 'exits-with-error',
            'Docker reports app (restarting, last exit unknown, restarted 2 times).' => null,
        ];

        foreach ($exits as $message => $class) {
            $report = $this->nothingAnswered(AppHealth::CHECK_RESTART_LOOPING, $message);
            $this->assertSame(
                trim('health-unknown app-restart-looping '.($class ?? '')),
                $report['failure']['signature'],
                $message
            );
        }
    }

    /**
     * The other verdicts name their cause already; their fingerprints, and the
     * Monitoring texts published against them, stay as they were.
     */
    public function test_other_health_verdicts_keep_their_signature(): void
    {
        $report = $this->report($this->details());

        $this->assertSame('health-placeholder', $report['failure']['signature']);
    }

    public function test_nothing_answering_with_no_failing_error_check_keeps_the_bare_signal(): void
    {
        $report = DeployReport::build([
            'id' => '01J000000000000000000000',
            'occurred_at' => 1757000000,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => 'shop',
            'latest' => [],
            'details' => [
                'deploy_strategy' => 'node',
                AppHealth::DETAIL_CHECKED => true,
                AppHealth::DETAIL_SERVING => 'unknown',
                AppHealth::DETAIL_CHECKS => [
                    ['id' => 'no-welcome-page', 'severity' => 'warning', 'message' => 'Still the welcome page.'],
                ],
            ],
            'error' => '',
            'signal' => 'health-unknown',
        ]);

        $this->assertSame('health-unknown', $report['failure']['signature']);
    }

    /**
     * `health-stopped` is the same kind of word as `health-unknown`: Docker holding no container of the stack, a
     * container that exited and a probe that could not run all end at it. Monitoring groups a health finding by rule
     * and stack, so on an account with no recorded strategy the whole group was "health stopped, no detail", while
     * the failing check that names the cause travelled with the event.
     */
    public function test_a_stopped_stack_is_signed_by_the_check_that_stopped_it(): void
    {
        $noContainer = $this->nothingAnswered(
            AppHealth::CHECK_APP_NO_CONTAINER,
            'The project has no application container. Docker lists no container for the project\'s stack, so nothing can answer on its address.',
            'shop',
            'stopped'
        );
        $exited = $this->nothingAnswered(
            AppHealth::CHECK_APP_STOPPED,
            'The application container is stopped. Docker reports app (Exited (1) 4 seconds ago).',
            'shop',
            'stopped'
        );

        $this->assertSame('health-stopped', $noContainer['failure']['rule']);
        $this->assertSame('health-stopped app-no-container', $noContainer['failure']['signature']);
        $this->assertSame('health-stopped app-stopped exits-with-error', $exited['failure']['signature']);
        $this->assertNotSame($noContainer['fingerprint'], $exited['fingerprint']);
    }

    /**
     * A probe that could not run reports `stopped` and no failed check: there is nothing to sign by, and a bare
     * `health-stopped` is what is left to say.
     */
    public function test_a_stopped_stack_with_no_failing_check_keeps_the_bare_signal(): void
    {
        $report = DeployReport::build([
            'id' => '01J000000000000000000000',
            'occurred_at' => 1757000000,
            'outcome' => DeployReport::OUTCOME_PARTIAL,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-1',
            'username' => 'shop',
            'latest' => [],
            'details' => [
                AppHealth::DETAIL_CHECKED => true,
                AppHealth::DETAIL_HEALTHY => false,
                AppHealth::DETAIL_SERVING => 'stopped',
            ],
            'error' => '',
            'signal' => 'health-stopped',
        ]);

        $this->assertSame('health-stopped', $report['failure']['signature']);
    }
}
