<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DependencyFailure;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A dependency that never came up is reported by what it printed, not by
 * compose's `dependency failed to start`.
 */
class DependencyFailureTest extends TestCase
{
    /** Limbas on postgres 18, from the issue's own payload. */
    private const COMPOSE_STDERR = <<<'TXT'
        time="2026-09-19T16:36:30Z" level=warning msg="/home/acct/project/docker-compose.yml: the attribute `version` is obsolete, it will be ignored, please remove it to avoid potential confusion"
         Container project-limbas_pgsql-1 Starting
         Container project-limbas_pgsql-1 Started
         Container project-limbas_pgsql-1 Waiting
         Container project-limbas_pgsql-1 Error dependency limbas_pgsql failed to start
        dependency failed to start: container project-limbas_pgsql-1 is unhealthy
        TXT;

    /** `docker logs project-limbas_pgsql-1`, the tail. */
    private const PGSQL_LOGS = <<<'TXT'
               upgrading the underlying database using "pg_upgrade" (which requires both
               versions).

        Error: in 18+, these Docker images are configured to store database data in a
               format which is compatible with "pg_ctlcluster" (specifically, using
               major-version-specific directory names).  This better reflects how
               PostgreSQL itself works, and how upgrades are to be performed.

               See also https://github.com/docker-library/postgres/pull/1259

               Counter to that, there appears to be PostgreSQL data in:
                 /var/lib/postgresql/data (unused mount/volume)
        TXT;

    public function test_the_container_compose_gave_up_on_is_named(): void
    {
        $this->assertSame(
            [['kind' => 'container', 'name' => 'project-limbas_pgsql-1', 'state' => 'unhealthy']],
            DependencyFailure::failed(self::COMPOSE_STDERR)
        );
    }

    public function test_an_exited_container_and_a_failed_one_shot_are_named_too(): void
    {
        $this->assertSame([
            ['kind' => 'container', 'name' => 'project-db-1', 'state' => 'exited with code 1'],
            ['kind' => 'service', 'name' => 'migrate', 'state' => 'exited with code 2'],
        ], DependencyFailure::failed(
            "dependency failed to start: container project-db-1 exited (1)\n"
            . 'service "migrate" didn\'t complete successfully: exit 2'
        ));
    }

    public function test_output_naming_no_dependency_names_none(): void
    {
        $this->assertSame([], DependencyFailure::failed("failed to solve: process \"/bin/sh -c npm ci\" did not complete successfully: exit code: 1\n"));
    }

    public function test_the_cause_starts_at_the_line_that_says_error(): void
    {
        $cause = DependencyFailure::cause(self::PGSQL_LOGS);

        $this->assertStringStartsWith('Error: in 18+, these Docker images are configured', $cause);
    }

    /** Compose's `name  | ` and docker's timestamps are not part of what it said. */
    public function test_log_prefixes_are_dropped(): void
    {
        $cause = DependencyFailure::cause(
            "db-1  | 2026-09-19T16:38:05.355051597Z 2026-09-19 16:38:05.355 UTC [1] LOG:  starting\n"
            . "db-1  | 2026-09-19T16:38:05.355074319Z 2026-09-19 16:38:05.356 UTC [1] FATAL:  data directory \"/var/lib/postgresql/data\" has wrong ownership\n"
        );

        $this->assertSame('2026-09-19 16:38:05.356 UTC [1] FATAL:  data directory "/var/lib/postgresql/data" has wrong ownership', $cause);
    }

    public function test_output_with_no_error_line_gives_its_last_lines(): void
    {
        $this->assertSame("a\nb\nc\nd", DependencyFailure::cause("a\nb\nc\nd\n"));
    }

    /**
     * End to end over the text the deploy reports from: the launcher puts the
     * line in front of compose's stderr, and the message leads with what
     * postgres said. Without it the message was compose's own line.
     */
    public function test_the_failure_message_quotes_the_dependency(): void
    {
        $line = DependencyFailure::describe('project-limbas_pgsql-1', 'unhealthy', DependencyFailure::cause(self::PGSQL_LOGS));
        $stderr = $line . "\n" . self::COMPOSE_STDERR;

        $message = DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertNotNull($message);
        $this->assertStringContainsString('The service project-limbas_pgsql-1 '.DependencyFailure::RUNNING, $message);
        $this->assertStringContainsString('Error: in 18+, these Docker images are configured to store database data in a format', $message);
        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);

        $before = FailureOutput::select(self::COMPOSE_STDERR);
        $this->assertStringNotContainsString('18+', (string) DeployFailureExplainer::explain($before) . $before);
    }

    /** The kill was told as a health check that timed out, and the out-of-memory rule would have blamed the build. */
    public function test_a_dependency_killed_for_memory_is_explained_as_that_with_its_limit(): void
    {
        $stderr = DependencyFailure::describe('project-n8n-1', 'unhealthy', '', 'Health check exceeded timeout (5s)', 192)
            . "\n" . 'dependency failed to start: container project-n8n-1 is unhealthy';

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringStartsWith('The service project-n8n-1 ran out of memory and the kernel killed it at its 192 MB limit,', $message);
        $this->assertStringContainsString('Raise the project\'s memory limit', $message);
        $this->assertStringNotContainsString('health check said', $message);
        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule'] ?? null);
    }

    /** A one-shot that exited non-zero is not left to the generic exit-code sentence. */
    public function test_it_wins_over_the_generic_exit_code_rule(): void
    {
        $stderr = DependencyFailure::describe('migrate', 'exited with code 1', 'Error: relation "users" does not exist')
            . "\nservice \"migrate\" didn't complete successfully: exit 1";

        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
    }

    /** MySQL that started fine but refuses the probe's login: its output has no error line. */
    private const MYSQL_LOGS = <<<'TXT'
        2026-10-13T15:36:12.101Z 1 [System] [MY-013577] [InnoDB] InnoDB initialization has ended.
        2026-10-13T15:36:12.300Z 0 [Warning] [MY-010068] [Server] CA certificate ca.pem is self signed.
        2026-10-13T15:36:12.301Z 0 [System] [MY-013602] [Server] Channel mysql_main configured to support TLS.
        2026-10-13T15:36:12.320Z 0 [System] [MY-010931] [Server] /usr/sbin/mysqld: ready for connections. Version: '8.0.46'  socket: '/var/run/mysqld/mysqld.sock'  port: 3306
        TXT;

    /** That container's `State.Health`, as its account's daemon gives it. */
    private const MYSQL_HEALTH = ['Status' => 'unhealthy', 'FailingStreak' => 30, 'Log' => [
        ['Start' => '2026-10-13T15:39:30Z', 'End' => '2026-10-13T15:39:30Z', 'ExitCode' => 0, 'Output' => ''],
        ['Start' => '2026-10-13T15:39:35Z', 'End' => '2026-10-13T15:39:35Z', 'ExitCode' => 1,
            'Output' => "ERROR 1045 (28000): Access denied for user 'wordpress'@'localhost' (using password: YES)\n"],
    ]];

    public function test_the_newest_failing_probe_is_quoted(): void
    {
        $this->assertSame(
            "ERROR 1045 (28000): Access denied for user 'wordpress'@'localhost' (using password: YES)",
            DependencyFailure::probe(self::MYSQL_HEALTH)
        );
    }

    public function test_a_probe_that_timed_out_is_quoted_too(): void
    {
        $this->assertSame(
            'Health check exceeded timeout (5s)',
            DependencyFailure::probe(['Status' => 'unhealthy', 'Log' => [['ExitCode' => -1, 'Output' => 'Health check exceeded timeout (5s)']]])
        );
    }

    public function test_no_health_log_quotes_nothing(): void
    {
        $this->assertSame('', DependencyFailure::probe(null));
        $this->assertSame('', DependencyFailure::probe(['Status' => 'starting', 'Log' => null]));
        $this->assertSame('', DependencyFailure::probe(['Status' => 'healthy', 'Log' => [['ExitCode' => 0, 'Output' => 'ok']]]));
    }

    /** The message names the probe's refusal, not only the healthy-looking startup lines. */
    public function test_an_unhealthy_dependency_leads_with_what_its_health_check_said(): void
    {
        $line = DependencyFailure::describe(
            'project-db-1',
            'unhealthy',
            DependencyFailure::cause(self::MYSQL_LOGS),
            DependencyFailure::probe(self::MYSQL_HEALTH),
        );
        $stderr = $line . "\ndependency failed to start: container project-db-1 is unhealthy";

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('The service project-db-1 '.DependencyFailure::RUNNING, $message);
        $this->assertStringContainsString("Its health check said: ERROR 1045 (28000): Access denied for user 'wordpress'@'localhost' (using password: YES). It printed: ", $message);
        $this->assertStringContainsString('It printed: ', $message);
        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
    }

    /** The dependency rule matches first, so it has to carry the way out the login rule would give. */
    public function test_a_refused_database_login_names_the_way_out(): void
    {
        $line = DependencyFailure::describe('project-db-1', 'unhealthy', DependencyFailure::cause(self::MYSQL_LOGS), DependencyFailure::probe(self::MYSQL_HEALTH));

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($line));

        $this->assertStringContainsString('(using password: YES). It printed: ', $message);
        $this->assertStringContainsString('The database was created by an earlier deploy and still expects the old password', $message);
        $this->assertStringEndsWith('The full output is in the deploy log.', $message);
    }

    public function test_another_dependency_failure_gets_no_password_advice(): void
    {
        $line = DependencyFailure::describe('project-limbas_pgsql-1', 'unhealthy', DependencyFailure::cause(self::PGSQL_LOGS));

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($line));

        $this->assertStringContainsString(DependencyFailure::RUNNING, $message);
        $this->assertStringNotContainsString('old password', $message);
    }

    /**
     * overmind-core/overmind's sandbox names the capability the hardener takes out of a repository's compose
     * file. Nothing in the sentence tells the user the engine will never grant it, so the rule has to.
     */
    public function test_a_dependency_needing_a_stripped_capability_says_the_engine_does_not_grant_it(): void
    {
        $stderr = DependencyFailure::describe(
            'project-sandbox-1',
            'unhealthy',
            'The sandbox needs CAP_SYS_PTRACE to see the files a run holds open.',
        )."\nContainer project-sandbox-1 Error dependency sandbox failed to start\n"
            ."Container project-app-1 not started: condition \"service_healthy\" of service \"sandbox\" not met\n"
            .'dependency failed to start: container project-sandbox-1 is unhealthy';

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
        $this->assertStringContainsString('The service project-sandbox-1 '.DependencyFailure::RUNNING, $message);
        $this->assertStringContainsString('a service that still needs CAP_SYS_PTRACE cannot start here', $message);
        $this->assertStringContainsString('It printed: The sandbox needs CAP_SYS_PTRACE', $message);
        // Ahead of the quote, which a long one would push past the 600 bytes the failure message keeps.
        $this->assertLessThan(mb_strpos($message, 'It printed:'), mb_strpos($message, 'cannot start here'));
    }

    /** A dependency whose database volume the previous major wrote: postgres 18 refuses it and says why. */
    public function test_a_database_volume_from_an_older_major_names_the_way_out(): void
    {
        $stderr = DependencyFailure::describe('project-database-1', 'unhealthy', DependencyFailure::cause(self::PGSQL_LOGS));

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('written by an older PostgreSQL major version', $message);
        $this->assertStringContainsString('resolves to PostgreSQL 18', $message);
        $this->assertStringContainsString('`postgres:17`', $message);
    }

    /**
     * clevis: its `api` service refuses to start until the variables it names are set, and neither the quote
     * nor "the full output is in the deploy log" tells the person deploying it where to set them.
     */
    public function test_a_dependency_stopping_on_missing_settings_names_them_and_where_they_go(): void
    {
        $said = 'ERROR: DB_USER, DB_NAME, DB_PASSWORD, REDIS_PASSWORD, JOB_SECRET_KEY and AUTH_SECRET must all be set '
            .'(the last two may come from the init-secrets volume)';
        $stderr = DependencyFailure::describe('api', 'unhealthy', $said)
            ."\nContainer init-secrets Exited\nContainer api Error dependency api failed to start\n"
            .'dependency failed to start: container project-api-1 is unhealthy';

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
        $this->assertStringContainsString('names environment variables the project does not set correctly: DB_USER, DB_NAME, DB_PASSWORD, REDIS_PASSWORD and 2 more', $message);
        $this->assertStringContainsString("Set them in the project's environment variables and deploy again.", $message);
        // Ahead of the quote, which a long one would push past the 600 bytes the failure message keeps.
        $this->assertLessThan(mb_strpos($message, 'It printed:'), mb_strpos($message, 'does not set correctly'));
    }

    /** openDesk: the value is there but refused, and the advice has to cover a wrong value as well as an absent one. */
    public function test_a_dependency_refusing_the_value_of_a_setting_still_names_it(): void
    {
        $stderr = DependencyFailure::describe('opendesk-opendesk-1', 'unhealthy', 'Error: CREDENTIALS_KEY must be 32 bytes, hex or base64 encoded');

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('does not set correctly: CREDENTIALS_KEY.', $message);
        $this->assertStringContainsString("Set it in the project's environment variables and deploy again.", $message);
    }

    /**
     * qdrant: the failure is the application's own health check asking for a program its image does not have.
     * Nothing here is a setting the user can add, so no environment-variable advice may appear.
     */
    public function test_a_health_check_missing_its_own_tool_gets_no_configuration_advice(): void
    {
        $stderr = DependencyFailure::describe(
            'project-qdrant-1',
            'unhealthy',
            "INFO qdrant::tonic: TLS disabled for gRPC API\nINFO qdrant::actix: Qdrant HTTP listening on 6333",
            'OCI runtime exec failed: exec failed: unable to start container process: exec: "wget": executable file not found in $PATH',
        );

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('Its health check said: OCI runtime exec failed', $message);
        $this->assertStringNotContainsString('environment variables', $message);
    }

    public function test_a_bracket_in_the_probe_output_cannot_end_its_quote_early(): void
    {
        $line = DependencyFailure::describe('project-db-1', 'unhealthy', 'started', 'failed [code 2] here');

        $this->assertSame('error: service project-db-1 '.DependencyFailure::RUNNING.' [health check: failed [code 2) here]: started', $line);
    }

    /**
     * owid-grapher on the Express strategy: a one-shot service runs a shell script that refuses to work without
     * its variables. Same gap as clevis, worded as a shell script words it, and it must not depend on the strategy.
     */
    public function test_a_script_refusing_to_run_without_a_variable_names_it(): void
    {
        $stderr = DependencyFailure::describe(
            'project-db-load-data-1',
            'unhealthy',
            '/app/create-test-db.sh: line 7: GRAPHER_TEST_DB_USER: Need to set GRAPHER_TEST_DB_USER non-empty',
        );

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('does not set correctly: GRAPHER_TEST_DB_USER.', $message);
        $this->assertStringContainsString("Set it in the project's environment variables and deploy again.", $message);
    }

    /** dmarcguard's `init` service points at the project environment variables without any refusal wording. */
    public function test_a_service_pointing_at_the_project_environment_names_its_variables(): void
    {
        $said = 'Error: set in the project\'s environment variables: IMAP_HOST (e.g. imap.gmail.com) '
            .'IMAP_USERNAME (e.g. user@example.com) IMAP_PASSWORD';
        $stderr = DependencyFailure::describe('project-init-1', 'exited with code 1', $said);

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('IMAP_HOST, IMAP_USERNAME, IMAP_PASSWORD', $message);
        $this->assertStringContainsString("Set them in the project's environment variables and deploy again.", $message);
    }

    /** Telegram-Archive lists "missing project environment variable(s)" and each name after the label. */
    public function test_a_service_reporting_missing_project_environment_variables_names_them(): void
    {
        $stderr = DependencyFailure::describe(
            'project-env-check-1',
            'exited with code 1',
            'telegram-archive: missing project environment variable(s): TELEGRAM_API_ID TELEGRAM_API_HASH TELEGRAM_PHONE',
        );

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('TELEGRAM_API_ID, TELEGRAM_API_HASH, TELEGRAM_PHONE', $message);
    }

    /**
     * voidauth refuses a database password it was not given while asking for a non-empty value; the compose file
     * pairs POSTGRES_PASSWORD with the application's own DB password, which only the person deploying can know.
     */
    public function test_a_service_refusing_a_non_empty_value_names_the_variable(): void
    {
        $stderr = DependencyFailure::describe(
            'project-voidauth-db-1',
            'exited with code 1',
            'Database is uninitialized and superuser password is not specified. You must specify POSTGRES_PASSWORD to a non-empty value for the superuser.',
        );

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('does not set correctly: POSTGRES_PASSWORD.', $message);
    }

    /** The qdrant health check stays without advice even though the wording around it changed nothing. */
    public function test_a_health_check_still_gets_no_advice_after_the_wider_patterns(): void
    {
        $stderr = DependencyFailure::describe(
            'project-qdrant-1',
            'unhealthy',
            'INFO qdrant::actix: Qdrant HTTP listening on 6333',
            'OCI runtime exec failed: exec failed: unable to start container process: exec: "wget": executable file not found in $PATH',
        );

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringNotContainsString('environment variables', $message);
    }

    /**
     * monica: its `app` container is unhealthy, its own health check failed without printing anything, and its
     * last lines are a completed startup. The sentence then read as if Apache's notices were the cause.
     */
    public function test_an_unhealthy_dependency_whose_health_check_printed_nothing_says_so(): void
    {
        $said = 'INFO Clearing the compiled events. INFO Cached events cleared successfully. '
            . "AH00558: apache2: Could not reliably determine the server's fully qualified domain name, using ".TestNetwork::container(3).'. '
            . '[Wed Nov 25 11:05:58.963952 2026] [mpm_prefork:notice] [pid 141:tid 141] AH00163: Apache/2.4.71 (Debian) PHP/8.4.28 configured -- resuming normal operations';
        $stderr = DependencyFailure::describe('monica-app-1', 'unhealthy', $said, DependencyFailure::probe([
            'Status' => 'unhealthy',
            'Log' => [['ExitCode' => 22, 'Output' => '']],
        ]))
            . "\nContainer monica-app-1 Error dependency app failed to start\n"
            . 'dependency failed to start: container monica-app-1 is unhealthy';

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('Its own health check never passed and printed nothing, so the reason is not in it', $message);
        $this->assertStringContainsString('probes the port the service serves', $message);
        // Ahead of the quote, which is exactly what reads as the cause.
        $this->assertLessThan(mb_strpos($message, 'It printed:'), mb_strpos($message, 'never passed and printed nothing'));
        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
    }

    /** Nothing printed at all: the advice still says what failed, and no empty quote follows it. */
    public function test_a_silent_health_check_with_no_output_still_explains_itself(): void
    {
        $stderr = DependencyFailure::describe('project-app-1', 'unhealthy', '', '');

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('never passed and printed nothing, so the reason is not in it', $message);
        $this->assertStringContainsString('check that its command exists in the image', $message);
        $this->assertStringNotContainsString('It printed:', $message);
    }

    /** An exited service is not a silent health check, and gets no advice about a check it does not run. */
    public function test_an_exited_dependency_gets_no_health_check_advice(): void
    {
        $stderr = DependencyFailure::describe('project-config-1', 'exited with code 1', 'element-call: ELEMENT_CALL_HOMESERVER_URL is not set');

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringNotContainsString('health check never passed', $message);
    }

    /**
     * dootask: the probe is a bare `curl`, so its progress meter came before `curl: (7) …` and the sentence kept
     * the meter instead of the reason. The meter is not part of what the check said.
     */
    public function test_curl_progress_meter_is_not_part_of_what_the_probe_said(): void
    {
        $meter = '% Total % Received % Xferd Average Speed Time Time Time Current Dload Upload Total Spent Left Speed'
            . "\n  0     0    0     0    0     0      0      0 --:--:-- --:--:-- --:--:--     0"
            . "\n  0     0    0     0    0     0      0      0 --:--:-- --:--:-- --:--:--     0"
            . "\ncurl: (7) Failed to connect to localhost port 80 after 0 ms: Could not connect to server";

        $probe = DependencyFailure::probe(['Status' => 'unhealthy', 'Log' => [['ExitCode' => 7, 'Output' => $meter]]]);
        $line = DependencyFailure::describe('dootask-php-', 'unhealthy', "INFO spawned: 'php' with pid 178", $probe);
        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($line));

        $this->assertSame('curl: (7) Failed to connect to localhost port 80 after 0 ms: Could not connect to server', $probe);
        $this->assertStringNotContainsString('% Total', $message);
        $this->assertStringContainsString('Its health check said: curl: (7) Failed to connect to localhost port 80 after 0 ms: Could not connect to server.', $message);
    }

    /** The line the container's own output gave: startup lines, then the fatal seed error that stopped it. */
    private const PLATYPUS_LOGS = <<<'TXT'
        ./apps/backend/.env not found. Continuing without it.
        {"level":30,"time":1795872067355,"pid":1,"hostname":"27b6c5858ee5","msg":"Serving on port: 4000"}
        {"level":60,"time":1795872067560,"pid":1,"hostname":"27b6c5858ee5","err":{"type":"NonRetryableSeedError","message":"ADMIN_PASSWORD environment variable is required to seed the initial admin user. Set ADMIN_PASSWORD and restart."}}
        TXT;

    /**
     * A JSON logger keeps the level and the message in fields, where the plain-text pattern never sees them, and prints
     * its startup notes the same way: quoting the last lines alone left the missing variable out of the message.
     */
    public function test_a_json_log_record_at_error_level_is_the_cause(): void
    {
        $cause = DependencyFailure::cause(self::PLATYPUS_LOGS);

        $this->assertStringStartsWith('{"level":60', $cause);
        $this->assertStringContainsString('ADMIN_PASSWORD environment variable is required', $cause);
    }

    /** An info-level record is a startup note, and several of them are still not a cause. */
    public function test_info_level_records_are_not_picked_as_the_cause(): void
    {
        $logs = '';
        for ($i = 1; $i <= 8; $i++) {
            $logs .= "{\"level\":30,\"msg\":\"note {$i}\"}\n";
        }

        $this->assertSame(
            implode("\n", array_map(static fn (int $i): string => "{\"level\":30,\"msg\":\"note {$i}\"}", range(3, 8))),
            DependencyFailure::cause($logs)
        );
    }

    /**
     * The message for the production payload: the error record that names the missing variable leads it, not the
     * startup notes.
     */
    public function test_the_message_quotes_the_error_record_instead_of_the_startup_notes(): void
    {
        $line = DependencyFailure::describe(
            'project-backend-1',
            'unhealthy',
            DependencyFailure::cause(self::PLATYPUS_LOGS),
            DependencyFailure::probe(['Status' => 'unhealthy', 'FailingStreak' => 5, 'Log' => [
                ['Start' => '2026-11-28T13:21:07Z', 'End' => '2026-11-28T13:21:12Z', 'ExitCode' => 1, 'Output' => ''],
            ]]),
        );
        $stderr = $line."\ndependency failed to start: container project-backend-1 is unhealthy";

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('The service project-backend-1 '.DependencyFailure::RUNNING, $message);
        $this->assertStringContainsString('It printed: {"level":60', $message);
        $this->assertStringContainsString('ADMIN_PASSWORD environment variable is required', $message);
        $this->assertStringNotContainsString('Serving on port: 4000', $message);
        $this->assertStringEndsWith('The full output is in the deploy log.', $message);
        $reasonEnd = strpos($message, 'ADMIN_PASSWORD environment variable is required') + strlen('ADMIN_PASSWORD environment variable is required');
        $this->assertLessThan(600, $reasonEnd, 'the reason has to survive the 600-byte telemetry clamp');
        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
    }

    /** Monica's app container, which started Apache and stayed up. */
    private const MONICA_LOGS = <<<'TXT'
        INFO Clearing the compiled events.
        INFO Cached events cleared successfully.
        AH00558: apache2: Could not reliably determine the server's fully qualified domain name, using the host's address. Set the 'ServerName' directive globally to suppress this message
        [mpm_prefork:notice] [pid 1] AH00163: Apache/2.4.71 (Debian) PHP/8.4.28 configured -- resuming normal operations
        TXT;

    /** SpacetimeDB, which printed its banner and listened. */
    private const SPACETIMEDB_LOGS = <<<'TXT'
         ___  ___  ___   ___ _____ ___ _____ ___  ___   ___
        / __|| _ \\/ __| / __|_   _| __|_   _| _ \\|   \\ / _ \\
        \\__ \\|  _/ (__ | (__  | | | _|  | | |   /| |) |  _/
        |___/|_|  \\___| \\___| |_| |___| |_| |_|_\\|___/ \\___|
        spacetimedb-standalone version: 2.16.3
        spacetimedb-standalone path: /opt/spacetime/spacetimedb-standalone
        Starting SpacetimeDB listening on localhost:3000
        TXT;

    /**
     * Compose gave up on the health check of a container that is still running. Saying it "did not start" and
     * quoting a web server's startup notes sends the user to the wrong place; the health check is the thing.
     */
    public function test_a_dependency_that_is_still_running_is_not_said_to_have_not_started(): void
    {
        foreach ([self::MONICA_LOGS, self::SPACETIMEDB_LOGS] as $logs) {
            $cause = DependencyFailure::cause($logs, false);
            $line = DependencyFailure::describe('monica-app-1', DependencyFailure::UNHEALTHY, $cause);
            $stderr = $line."\nContainer monica-app-1 Error dependency app failed to start\ndependency failed to start: container monica-app-1 is unhealthy";

            $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

            $this->assertSame('', $cause);
            $this->assertSame('error: service monica-app-1 '.DependencyFailure::RUNNING, $line);
            $this->assertStringContainsString('The service monica-app-1 '.DependencyFailure::RUNNING.', so the application was not started.', $message);
            $this->assertStringContainsString('never passed and printed nothing, so the reason is not in it', $message);
            $this->assertStringNotContainsString('It printed:', $message);
            $this->assertStringNotContainsString('AH00558', $message);
            $this->assertStringNotContainsString('spacetimedb-standalone', $message);
            $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
        }
    }

    /** A line written before this wording still reads as a running dependency whose health check failed. */
    public function test_the_earlier_unhealthy_wording_is_still_explained(): void
    {
        $message = (string) DeployFailureExplainer::explain(FailureOutput::select('error: service db did not start (unhealthy)'));

        $this->assertStringContainsString('The service db '.DependencyFailure::RUNNING, $message);
    }

    /** ScyllaDB's own output names its exception without the word "error": that line is still the cause. */
    public function test_a_running_dependency_that_names_an_exception_is_still_quoted(): void
    {
        $cause = DependencyFailure::cause(
            "Traceback (most recent call last):\n"
            ."  File \"/usr/bin/scylla\", line 8, in <module>\n"
            ."RuntimeError: Failed to get \"http://localhost:10000/storage_service/scylla_release_version\" due to the following error: <urlopen error [Errno 111] Connection refused>\n",
            false,
        );

        $this->assertStringStartsWith('Traceback (most recent call last):', $cause);
        $this->assertStringContainsString('RuntimeError: Failed to get', $cause);
    }

    /** A Django traceback: the indented `raise` line says what the app refuses to start without. */
    public function test_a_traceback_frame_is_a_cause_too(): void
    {
        $cause = DependencyFailure::cause(
            "File \"<frozen importlib._bootstrap>\", line 690, in _load_unlocked\n"
            ."File \"/app/backend/settings.py\", line 65, in <module>\n"
            ."    raise ImproperlyConfigured('SECRET_KEY must be set when DEBUG is off.')\n"
            ."django.core.exceptions.ImproperlyConfigured: SECRET_KEY must be set when DEBUG is off.\n",
            false,
        );

        $this->assertStringContainsString("raise ImproperlyConfigured('SECRET_KEY must be set when DEBUG is off.')", $cause);
        $this->assertStringContainsString('django.core.exceptions.ImproperlyConfigured: SECRET_KEY must be set when DEBUG is off.', $cause);
    }

    /** A one-shot that exited says why it exited: its last lines are still quoted when nothing names an error. */
    public function test_an_exited_service_still_quotes_its_last_lines(): void
    {
        $this->assertSame("a\nb", DependencyFailure::cause("a\nb\n", true));
        $this->assertSame('', DependencyFailure::cause("a\nb\n", false));
    }

    /** setube/stb on Ubuntu 26.04 (kernel 7.0.0-22): `mongo:latest` writes one fatal record and exits, restarting. */
    private const MONGODB_KERNEL_LOGS = <<<'TXT'
        mongodb  | 2026-12-21T01:57:58.101Z {"t":{"$date":"2026-12-21T01:57:58.100+00:00"},"s":"I",  "c":"CONTROL",  "id":23285,   "ctx":"main","msg":"Automatically disabling TLS 1.0 and TLS 1.1, to force-enable TLS 1.1 specify --sslDisabledProtocols 'TLS1_0'; to force-enable TLS 1.0 specify --sslDisabledProtocols 'none'"}
        mongodb  | 2026-12-21T01:58:00.655796580Z {"t":{"$date":"2026-12-21T01:58:00.654+00:00"},"s":"F",  "c":"CONTROL",  "id":12257600,"ctx":"main","msg":"MongoDB cannot start: Linux kernel versions 6.19.0 through 7.0.13 have a known incompatibility with this version of MongoDB. See https://jira.mongodb.org/browse/SERVER-121912 for more information."}
        TXT;

    /**
     * MongoDB's structured log keeps the severity in `"s"`, so neither the plain-text pattern nor the `"level"` one saw
     * its fatal record, and a still-running (restarting) dependency was reported as having printed nothing.
     */
    public function test_a_mongodb_fatal_record_is_the_cause_without_its_timestamp(): void
    {
        $cause = DependencyFailure::cause(self::MONGODB_KERNEL_LOGS, false);

        $this->assertStringStartsWith('MongoDB cannot start: Linux kernel versions 6.19.0 through 7.0.13', $cause);
        $this->assertStringNotContainsString('$date', $cause);
        $this->assertStringNotContainsString('TLS 1.0', $cause);
    }

    public function test_a_mongodb_record_keeps_its_attributes_and_info_records_are_not_causes(): void
    {
        $error = '{"t":{"$date":"2026-12-21T01:58:00.654+00:00"},"s":"E",  "c":"STORAGE",  "id":22312,"ctx":"initandlisten",'
            .'"msg":"Error creating journal directory","attr":{"directory":"/data/db/journal","error":"Permission denied"}}';

        $this->assertSame(
            'Error creating journal directory {"directory":"/data/db/journal","error":"Permission denied"}',
            DependencyFailure::cause("mongodb  | {$error}", false)
        );
        $this->assertSame('', DependencyFailure::cause(
            'mongodb  | {"t":{"$date":"2026-12-21T01:58:00.654+00:00"},"s":"I",  "c":"NETWORK",  "id":23016,"ctx":"listener","msg":"Waiting for connections"}',
            false
        ));
    }

    public function test_a_mongodb_refusing_the_kernel_names_the_way_out(): void
    {
        $stderr = DependencyFailure::describe('mongodb', 'unhealthy', DependencyFailure::cause(self::MONGODB_KERNEL_LOGS, false))
            ."\nContainer mongodb Error dependency mongodb failed to start\n"
            .'dependency failed to start: container mongodb is unhealthy';

        $message = (string) DeployFailureExplainer::explain(FailureOutput::select($stderr));

        $this->assertStringContainsString('refuses to run on the server\'s Linux kernel', $message);
        $this->assertStringContainsString('`mongo:7.0`', $message);
        $this->assertStringContainsString('It printed: MongoDB cannot start: Linux kernel versions', $message);
        // It said why, so the advice about a silent check is not added.
        $this->assertStringNotContainsString('printed nothing', $message);
        $this->assertLessThan(600, strpos($message, '`mongo:8.2`'), 'the way out has to survive the 600-byte telemetry clamp');
        $this->assertSame('dependency-failed', DeployFailureExplainer::match($stderr)['rule']);
    }

    /** freeitsm: `mysqladmin` starts its error with BEL (0x07), which reached the failure message and Monitoring. */
    public function test_control_characters_a_probe_prints_are_not_quoted(): void
    {
        $probe = DependencyFailure::probe(['Status' => 'unhealthy', 'Log' => [[
            'ExitCode' => 1,
            'Output' => "\x07mysqladmin: connect to server at '".TestNetwork::LOOPBACK."' failed\nerror: 'Can't connect to MySQL server on '".TestNetwork::LOOPBACK.":3306' (111)'\n",
        ]]]);

        $line = DependencyFailure::describe('project-db-1', 'unhealthy', '', $probe);

        $this->assertStringNotContainsString("\x07", $line);
        $this->assertStringContainsString("[health check: mysqladmin: connect to server at '".TestNetwork::LOOPBACK."' failed error:", $line);
    }
}
