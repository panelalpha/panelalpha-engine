<?php

namespace Tests\Unit\Deploy;

use App\Lib\Findings\Finding;
use App\System\Project\Dind\AppHealth;
use App\Lib\Deploy\Health\CheckResult;
use App\Lib\Deploy\Health\CheckRunner;
use App\Lib\Deploy\Health\HealthCheck;
use PHPUnit\Framework\TestCase;

/**
 * A crash-loop is not a queue worker. With no port answering, the runtime checks have nothing to ask, so the container
 * state decides: a worker sits in `running`, while PocketBase (help and exit 0) and Miniflux (no PostgreSQL) sit in
 * `restarting`.
 */
class RestartLoopCheckTest extends TestCase
{
    /** PocketBase's, as `docker compose ps --format json --all` printed it. */
    private const CRASH_LOOP = <<<'JSON'
        {"Name":"pocketbase-app-1","Service":"app","State":"restarting","Status":"Restarting (0) 22 seconds ago","ExitCode":0,"Publishers":[]}
        JSON;

    /** A worker: publishes nothing, answers nothing, perfectly healthy. */
    private const HEALTHY_WORKER = <<<'JSON'
        {"Name":"queue-worker-1","Service":"worker","State":"running","Status":"Up 4 minutes","ExitCode":0,"Publishers":[]}
        JSON;

    public function test_a_restarting_container_is_reported_as_a_failed_check(): void
    {
        $check = AppHealth::restartLoopFrom(self::CRASH_LOOP);

        $this->assertNotNull($check, 'a crash-loop must not come back as an empty check list');
        $this->assertSame('app-restart-looping', $check['id']);
        $this->assertSame(CheckResult::STATUS_FAIL, $check['status']);
        $this->assertSame(HealthCheck::SEVERITY_ERROR, $check['severity']);
    }

    /** The service and Docker's own words for it, so the report is actionable. */
    public function test_it_names_the_service_and_quotes_dockers_status(): void
    {
        $check = AppHealth::restartLoopFrom(self::CRASH_LOOP);

        $this->assertStringContainsString('app', $check['detail']);
        $this->assertStringContainsString('Restarting (0) 22 seconds ago', $check['detail']);
        $this->assertStringContainsString('container output', $check['fix']);
    }

    /**
     * The verdict has to name the crash loop, not settle for `unknown`: the endpoint documents `restarting` for it.
     *
     * @group system-apphealth-parity
     */
    public function test_a_crash_loop_declares_its_own_serving_word(): void
    {
        $check = AppHealth::restartLoopFrom(self::CRASH_LOOP);
        $this->assertNotNull($check);

        $this->assertSame(
            CheckRunner::SERVING_RESTARTING,
            AppHealth::servingWithRestartLoop(CheckRunner::SERVING_UNKNOWN, $check),
            'nothing answered and the container keeps exiting'
        );
        $this->assertSame(
            CheckRunner::SERVING_OK,
            AppHealth::servingWithRestartLoop(CheckRunner::SERVING_OK, $check),
            'another service answered as the application'
        );
        $this->assertSame(
            CheckRunner::SERVING_STOPPED,
            AppHealth::servingWithRestartLoop(CheckRunner::SERVING_UNKNOWN, ['id' => AppHealth::CHECK_APP_STOPPED])
        );
    }

    /**
     * @group system-apphealth-parity
     */
    public function test_a_crash_loop_does_not_get_the_dismissible_warning(): void
    {
        if (!(new \ReflectionClass(AppHealth::class))->hasConstant('NOT_ANSWERING_RESTARTING')) {
            $this->markTestSkipped('System AppHealth does not define NOT_ANSWERING_RESTARTING yet');
        }

        $details = [
            AppHealth::DETAIL_CHECKED => true,
            AppHealth::DETAIL_HEALTHY => false,
            AppHealth::DETAIL_SERVING => AppHealth::SERVING_RESTARTING,
            AppHealth::DETAIL_PORTS => [['port' => 8080, 'status' => 'fail', 'http_code' => null]],
            AppHealth::DETAIL_CHECKS => [],
        ];

        $warnings = array_map(static fn (Finding $finding): string => $finding->message, AppHealth::servingWarnings($details));

        $this->assertContains(AppHealth::NOT_ANSWERING_RESTARTING, $warnings);
        $this->assertNotContains(AppHealth::NOT_ANSWERING, $warnings);
    }

    /** A worker publishing no port still gets the sentence written for it. */
    public function test_a_non_answering_non_crashing_app_keeps_the_dismissible_warning(): void
    {
        $details = [
            AppHealth::DETAIL_CHECKED => true,
            AppHealth::DETAIL_HEALTHY => false,
            AppHealth::DETAIL_SERVING => CheckRunner::SERVING_UNKNOWN,
            AppHealth::DETAIL_PORTS => [['port' => 8080, 'status' => 'fail', 'http_code' => null]],
            AppHealth::DETAIL_CHECKS => [],
        ];

        $this->assertEquals([new Finding(AppHealth::CODE_NOT_ANSWERING, AppHealth::NOT_ANSWERING)], AppHealth::servingWarnings($details));
    }

    /** The whole point: a worker must stay silent. */
    public function test_a_running_worker_produces_no_check(): void
    {
        $this->assertNull(AppHealth::restartLoopFrom(self::HEALTHY_WORKER));
    }

    /** One restarting service among healthy ones still counts. */
    public function test_it_finds_a_restarting_service_beside_healthy_ones(): void
    {
        $check = AppHealth::restartLoopFrom(
            self::HEALTHY_WORKER . "\n" . self::CRASH_LOOP . "\n"
            . '{"Name":"db-1","Service":"db","State":"running","Status":"Up 5 minutes (healthy)"}'
        );

        $this->assertNotNull($check);
        $this->assertSame(['app (Restarting (0) 22 seconds ago)'], $check['evidence']['restarting']);
    }

    /** Nothing to read is not a crash-loop. */
    public function test_empty_or_unreadable_output_produces_no_check(): void
    {
        $this->assertNull(AppHealth::restartLoopFrom(''));
        $this->assertNull(AppHealth::restartLoopFrom("   \n\n  "));
        $this->assertNull(AppHealth::restartLoopFrom("not json at all\n{broken"));
    }

    /**
     * Docker's backoff parks a crash-looping container in `exited` between attempts, so the same loop reads as `restarting`
     * or `exited` depending on when it is asked.
     */
    public function test_a_container_exited_between_restarts_still_reports(): void
    {
        $check = AppHealth::restartLoopFrom(
            '{"Name":"wekan-app","Service":"wekan","State":"exited","Status":"Exited (137) 2 seconds ago","ExitCode":137}'
        );

        $this->assertNotNull($check, 'the backoff half of a crash loop is still a crash loop');
        $this->assertSame('app-restart-looping', $check['id']);
        $this->assertStringContainsString('Exited (137)', $check['detail']);
    }

    /** A one-shot job that finished is allowed to have finished. */
    public function test_a_clean_exit_is_not_a_crash(): void
    {
        $this->assertNull(AppHealth::restartLoopFrom(
            '{"Name":"migrate-1","Service":"migrate","State":"exited","Status":"Exited (0) 1 minute ago","ExitCode":0}'
        ));
    }

    /** A row with no Service name still reports, rather than being dropped. */
    public function test_a_row_without_a_service_name_still_reports(): void
    {
        $check = AppHealth::restartLoopFrom('{"State":"restarting","Status":"Restarting (1) 3 seconds ago"}');

        $this->assertNotNull($check);
        $this->assertStringContainsString('a service', $check['detail']);
    }

    /** A looping helper beside the app is named as a backing service, and the check still fails. */
    public function test_a_helper_crashing_beside_the_app_is_named_as_a_backing_service(): void
    {
        $rows = <<<'JSON'
            {"Name":"jawanndenn-app-1","Service":"app","State":"running","Status":"Up 40 seconds","ExitCode":0}
            {"Name":"jawanndenn-postgres-1","Service":"postgres","State":"restarting","Status":"Restarting (1) 5 seconds ago","ExitCode":1}
            JSON;

        $check = AppHealth::restartLoopFrom($rows, ['app']);

        $this->assertNotNull($check, 'a looping helper still fails the check');
        $this->assertSame(AppHealth::CHECK_RESTART_LOOPING, $check['id']);
        $this->assertSame(CheckResult::STATUS_FAIL, $check['status']);
        $this->assertSame(HealthCheck::SEVERITY_ERROR, $check['severity']);
        $this->assertSame('A backing service is restarting: postgres (Restarting (1) 5 seconds ago).', $check['title']);
        $this->assertSame(
            'The application itself is not restarting, but what it needs from postgres may not be there.'
            . ' Nothing answered on any published port; the application may be waiting for postgres.',
            $check['detail']
        );
        $this->assertSame('Read the container output of postgres; the reason it exits is there.', $check['fix']);
        $this->assertSame(['restarting' => ['postgres (Restarting (1) 5 seconds ago)']], $check['evidence']);
    }

    /** The internal fixture: a one-shot `crash` exits 3 next to an `app` that is up. */
    public function test_a_failed_one_shot_job_is_not_the_application_crash_looping(): void
    {
        $rows = <<<'JSON'
            {"Name":"fixture-app-1","Service":"app","State":"running","Status":"Up 1 minute","ExitCode":0}
            {"Name":"fixture-crash-1","Service":"crash","State":"exited","Status":"Exited (3) 50 seconds ago","ExitCode":3}
            JSON;

        $this->assertStringStartsWith(
            'The application is restarting',
            AppHealth::restartLoopFrom($rows)['title'],
            'without the app\'s services there is nothing to tell a job from the app'
        );

        $check = AppHealth::restartLoopFrom($rows, ['app']);
        $this->assertNotNull($check, 'a failed job is still a failed check');
        $this->assertSame('A backing service is restarting: crash (Exited (3) 50 seconds ago).', $check['title']);
        $this->assertStringNotContainsString('The application is restarting', $check['title'] . ' ' . $check['detail']);
    }

    /** The application itself is still reported as the application, helpers beside it or not. */
    public function test_the_application_restarting_is_still_reported(): void
    {
        $rows = <<<'JSON'
            {"Service":"app","State":"restarting","ExitCode":1,"Status":"Restarting (1) 4 seconds ago"}
            {"Service":"db","State":"restarting","ExitCode":1,"Status":"Restarting (1) 2 seconds ago"}
            JSON;

        $check = AppHealth::restartLoopFrom($rows, ['app']);

        $this->assertNotNull($check);
        $this->assertSame('The application is restarting, not running.', $check['title']);
        $this->assertStringContainsString('app (Restarting (1) 4 seconds ago)', $check['detail']);
    }

    /** A row without a service name cannot be told from the app, so it is not called a backing service. */
    public function test_a_row_without_a_service_name_is_not_called_a_backing_service(): void
    {
        $check = AppHealth::restartLoopFrom('{"State":"restarting","Status":"Restarting (1) 3 seconds ago"}', ['app']);

        $this->assertSame('The application is restarting, not running.', $check['title']);
    }

    /** A job is recognised from the compose file, not from a marker. */
    public function test_a_job_service_is_detected_from_the_compose_file(): void
    {
        if (!method_exists(AppHealth::class, 'datastoreRolesFrom')) {
            $this->markTestSkipped('System AppHealth does not expose datastoreRolesFrom yet');
        }

        $roles = AppHealth::datastoreRolesFrom(
            "services:\n  migrate:\n    image: app\n    command: ./manage.py migrate\n"
            . "  app:\n    image: app\n    ports: [\"8000:8000\"]\n"
        );

        $this->assertSame('job', $roles['migrate'] ?? null);
        $this->assertArrayNotHasKey('app', $roles);
    }
}
