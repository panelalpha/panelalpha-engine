<?php

namespace Tests\Integration\System;

use App\Support\JobBudget;
use App\System;
use App\System\Services\Mysql;
use App\System\Services\Mysql\ImportAccount;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MysqlDumpRestoreTest extends TestCase
{
    private const CLIENT = '/usr/local/lib/panelalpha/pa-root';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'env.USERS_DB_HOST' => 'db.example.test',
            'env.USERS_DB_USERNAME' => 'backup_user',
            'env.USERS_DB_PASSWORD' => 'secret',
        ]);
    }

    public function test_the_dump_runs_in_sites_db_and_is_gzipped_in_core(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: true, lastLine: "-- Dump completed on 2026-10-09 12:00:00\n"));

        $mysql->dumpToGzip('alice_app', '/tmp/alice_app.sql.gz');

        $this->assertCount(2, $recorded);
        $this->assertSame(
            ['bash', '-c', "set -o pipefail; ".self::CLIENT." compose.sitesDbDump -- /opt/panelalpha/shared-hosting alice_app '' | gzip -c > '/tmp/alice_app.sql.gz'"],
            $recorded[0]['cmd'],
        );
        $this->assertSame(
            self::CLIENT." compose.sitesDbDump -- /opt/panelalpha/shared-hosting alice_app ''",
            self::request($recorded[0]['cmd'][2]),
            'the password stays inside sites-db, read there from the container\'s own environment',
        );
    }

    public function test_a_dump_without_its_completion_line_fails_the_backup(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: true, lastLine: "INSERT INTO `t` VALUES (1"));

        try {
            $mysql->dumpToGzip('alice_app', '/tmp/alice_app.sql.gz');
            $this->fail('the incomplete dump should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('the dump of alice_app is incomplete', $e->getMessage());
        }

        $this->assertSame(['bash', '-c', "set -o pipefail; rm -f '/tmp/alice_app.sql.gz'"], $recorded[2]['cmd']);
    }

    public function test_a_failed_dump_fails_the_backup_and_removes_the_partial_file(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: false));

        try {
            $mysql->dumpToGzip('alice_app', '/tmp/alice_app.sql.gz');
            $this->fail('the dump should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('mysqldump failed: boom', $e->getMessage());
        }

        $this->assertCount(2, $recorded);
        $this->assertSame(['bash', '-c', "set -o pipefail; rm -f '/tmp/alice_app.sql.gz'"], $recorded[1]['cmd']);
    }

    public function test_a_given_timeout_caps_the_dump_and_its_completion_check(): void
    {
        $recorded = [];
        $mysql = (new Mysql($this->recordingSystem($recorded, successful: true, lastLine: "-- Dump completed on 2026-10-09 12:00:00\n")))
            ->withTimeout(120);

        $mysql->dumpToGzip('alice_app', '/tmp/alice_app.sql.gz');

        $this->assertNotEmpty($recorded);
        foreach ($recorded as $call) {
            $this->assertSame(120, $call['timeout'], 'the dump must stop at the given timeout');
        }
    }

    public function test_without_a_timeout_the_dump_uses_the_single_command_window(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: true, lastLine: "-- Dump completed on 2026-10-09 12:00:00\n"));

        $mysql->dumpToGzip('alice_app', '/tmp/alice_app.sql.gz');

        $this->assertNotEmpty($recorded);
        foreach ($recorded as $call) {
            $this->assertSame(JobBudget::COMMAND_SECONDS, $call['timeout']);
        }
    }

    public function test_the_restore_feeds_the_dump_to_mariadb_in_sites_db(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: true));

        $mysql->restoreFromGzip('alice_app', '/tmp/alice_app.sql.gz');

        $this->assertCount(1, $recorded);
        $this->assertSame(
            ['bash', '-c', "set -o pipefail; gunzip -c '/tmp/alice_app.sql.gz' | sed -e 's/^INSERT INTO /REPLACE INTO /' | ".self::CLIENT.' compose.sitesDbRestore -- /opt/panelalpha/shared-hosting alice_app'],
            $recorded[0]['cmd'],
        );
        $this->assertSame(
            self::CLIENT.' compose.sitesDbRestore -- /opt/panelalpha/shared-hosting alice_app',
            self::request($recorded[0]['cmd'][2]),
        );
    }

    public function test_the_restore_loads_the_dump_rows_as_replace_so_a_row_the_site_wrote_meanwhile_does_not_fail_it(): void
    {
        $dump = "DROP TABLE IF EXISTS `wp_options`;\n"
            ."CREATE TABLE `wp_options` (`option_id` int, `option_name` varchar(191), PRIMARY KEY (`option_id`));\n"
            ."LOCK TABLES `wp_options` WRITE;\n"
            ."INSERT INTO `wp_options` VALUES (1,'cron'),(2,'INSERT INTO kept as data');\n"
            ."UNLOCK TABLES;\n";
        $recorded = [];
        (new Mysql($this->recordingSystem($recorded, successful: true)))->restoreFromGzip('alice_app', '/tmp/alice_app.sql.gz');
        $script = substr($recorded[0]['cmd'][2], strlen('set -o pipefail; '));
        $filter = explode(' | ', $script)[1];

        $process = Process::fromShellCommandline($filter);
        $process->setInput($dump);
        $process->mustRun();

        $this->assertSame(
            str_replace("INSERT INTO `wp_options` VALUES", "REPLACE INTO `wp_options` VALUES", $dump),
            $process->getOutput(),
        );
    }

    public function test_a_failed_restore_reports_the_client_error_and_never_the_rows_it_was_fed(): void
    {
        $rows = "INSERT INTO `wp_options` VALUES (1,'cron','".str_repeat('a:1:{s:4:\"hook\";}', 3000)."','yes');";
        $stderr = "--------------\n{$rows}\n--------------\n\n"
            ."ERROR 1062 (23000) at line 158: Duplicate entry 'cron' for key 'option_name'\n";
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: false, errorOutput: $stderr));

        try {
            $mysql->restoreFromGzip('alice_app', '/tmp/alice_app.sql.gz');
            $this->fail('the restore should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                "database restore failed: ERROR 1062 (23000) at line 158: Duplicate entry 'cron' for key 'option_name'",
                $e->getMessage(),
            );
        }
    }

    public function test_a_failure_reason_without_a_client_error_keeps_the_last_lines_cut_short(): void
    {
        $reason = Mysql::failureReason("one\ntwo\n\nthree\nfour ".str_repeat('x', 1000)."\n");

        $lines = explode("\n", $reason);
        $this->assertSame(['two', 'three'], array_slice($lines, 0, 2));
        $this->assertSame(300, mb_strlen($lines[2]));
        $this->assertStringEndsWith('…', $lines[2]);
    }

    public function test_a_dump_of_another_database_is_rewritten_in_sites_db_as_it_is_loaded(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: true));

        $mysql->restoreCopyFromGzip('alice_app', 'bob_app', '/tmp/alice_app.sql.gz', new ImportAccount('bob_app'));

        $this->assertCount(1, $recorded);
        $this->assertSame(
            ['bash', '-c', "set -o pipefail; gunzip -c '/tmp/alice_app.sql.gz' | ".self::CLIENT.' compose.sitesDbRestoreCopy -- /opt/panelalpha/shared-hosting alice_app bob_app bob_app'],
            $recorded[0]['cmd'],
        );
    }

    public function test_a_hyphenated_database_name_reaches_mariadb_as_a_plain_argument(): void
    {
        $recorded = [];
        $mysql = new Mysql($this->recordingSystem($recorded, successful: true, lastLine: "-- Dump completed on 2026-10-09 12:00:00\n"));

        $mysql->dumpToGzip('alice_my-db', '/tmp/alice_my-db.sql.gz');
        $mysql->restoreFromGzip('alice_my-db', '/tmp/alice_my-db.sql.gz');

        $this->assertSame(
            self::CLIENT." compose.sitesDbDump -- /opt/panelalpha/shared-hosting alice_my-db ''",
            self::request($recorded[0]['cmd'][2]),
        );
        $this->assertSame(
            self::CLIENT.' compose.sitesDbRestore -- /opt/panelalpha/shared-hosting alice_my-db',
            self::request($recorded[2]['cmd'][2]),
        );
        $this->assertStringEndsWith("| gzip -c > '/tmp/alice_my-db.sql.gz'", $recorded[0]['cmd'][2]);
    }

    public function test_invalid_database_name_is_rejected(): void
    {
        $recorded = [];
        $system = $this->recordingSystem($recorded, successful: true);
        $mysql = new Mysql($system);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid database name');

        $mysql->dumpToGzip('bad;name', '/tmp/x.sql.gz');
    }

    public function test_dump_requires_system(): void
    {
        $mysql = new Mysql(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Mysql dump/restore requires an Engine System');

        $mysql->dumpToGzip('alice_app', '/tmp/x.sql.gz');
    }

    /**
     * @param list<array{cmd: list<string>, env: array<string, string>, timeout: int}> $recorded
     */
    private function recordingSystem(array &$recorded, bool $successful, string $lastLine = '', string $errorOutput = 'boom'): System
    {
        return new class ($recorded, $successful, $lastLine, $errorOutput) extends System {
            /** @param list<array{cmd: list<string>, env: array<string, string>, timeout: int}> $recorded */
            public function __construct(
                private array &$recorded,
                private bool $successful,
                private string $lastLine,
                private string $errorOutput,
            ) {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? $cmd : [$cmd];
                $this->recorded[] = ['cmd' => $argv, 'env' => $env, 'timeout' => $timeout];
                $successful = $this->successful;
                $output = str_contains($argv[2] ?? '', 'tail -n 1') ? $this->lastLine : '';

                return new class ($successful, $output, $this->errorOutput) extends Process {
                    public function __construct(private bool $ok, private string $out, private string $err)
                    {
                        parent::__construct(['php', '-r', '']);
                    }

                    public function isSuccessful(): bool
                    {
                        return $this->ok;
                    }

                    public function getErrorOutput(): string
                    {
                        return $this->ok ? '' : $this->err;
                    }

                    public function getOutput(): string
                    {
                        return $this->out;
                    }
                };
            }
        };
    }

    /** The broker request in a shell line, after `set -o pipefail;` or a pipe, up to the next pipe. */
    private static function request(string $script): string
    {
        foreach (explode(' | ', substr($script, strlen('set -o pipefail; '))) as $part) {
            if (str_starts_with($part, self::CLIENT)) {
                return $part;
            }
        }

        throw new \RuntimeException("no broker request in {$script}");
    }
}
