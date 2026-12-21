<?php

namespace Tests\Integration\System\Pgsql;

use App\System;
use App\System\Privileged;
use App\System\Privileged\RootEngineComposeLines;
use App\System\Services\Pgsql;
use Symfony\Component\Process\Process;
use Tests\Support\FakePgsqlServer;
use Tests\TestCase;

/**
 * Dumps, restores and copies are root broker actions run inside sites-pgsql,
 * whose client tools match its server; what they run there, a dump without
 * owners or grants and a restore as the database's owner role, is the broker's
 * and its own tests pin it.
 */
class PgsqlDumpRestoreTest extends TestCase
{
    public function test_the_dump_is_asked_of_the_broker_and_checked_for_its_trailer(): void
    {
        $recorded = [];
        $pgsql = new Pgsql($this->recordingSystem($recorded, successful: true, tail: "--\n-- PostgreSQL database dump complete\n--\n\n\\unrestrict Z2jzN74pvD8x2dgj\n\n"));

        $pgsql->dumpToGzip('shop_app', '/tmp/shop_app.sql.gz');

        $this->assertSame(
            'set -o pipefail; '.self::lines()->sitesPgsqlDump('shop_app')." | gzip -c > '/tmp/shop_app.sql.gz'",
            $recorded[0][2]
        );
        $this->assertStringContainsString("gzip -cd '/tmp/shop_app.sql.gz' | tail -n 20", $recorded[1][2]);
    }

    public function test_a_dump_without_its_trailer_fails_and_is_removed(): void
    {
        $recorded = [];
        $pgsql = new Pgsql($this->recordingSystem($recorded, successful: true, tail: "COPY public.t (id) FROM stdin;\n1\n"));

        try {
            $pgsql->dumpToGzip('shop_app', '/tmp/shop_app.sql.gz');
            $this->fail('the incomplete dump should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('the dump of shop_app is incomplete', $e->getMessage());
        }

        $this->assertSame(['bash', '-c', "set -o pipefail; rm -f '/tmp/shop_app.sql.gz'"], $recorded[2]);
    }

    public function test_the_restore_pipes_the_dump_to_the_broker(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $pgsql = new Pgsql($this->recordingSystem($recorded, successful: true), fn (string $db): \PDO => $server->pgsql()->connection($db));
        $pgsql->databases()->createDatabase('shop_app');

        $pgsql->restoreFromGzip('shop_app', '/tmp/shop_app.sql.gz');

        $this->assertSame(
            "set -o pipefail; gunzip -c '/tmp/shop_app.sql.gz' | ".self::lines()->sitesPgsqlRestore('shop_app'),
            $recorded[0][2]
        );
        $this->assertContains('ALTER ROLE "shop_app:load" LOGIN PASSWORD NULL', $server->sql());
        $this->assertContains('GRANT "shop_app:owner" TO "shop_app:load"', $server->sql());
        $this->assertContains('ALTER ROLE "shop_app:load" NOLOGIN PASSWORD NULL', $server->sql());
        $this->assertContains('REVOKE "shop_app:owner" FROM "shop_app:load"', $server->sql());
    }

    public function test_a_copy_streams_one_database_into_the_other(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $pgsql = new Pgsql($this->recordingSystem($recorded, successful: true), fn (string $db): \PDO => $server->pgsql()->connection($db));
        $pgsql->databases()->createDatabase('stage_app');

        $pgsql->copyDatabase('shop_app', 'stage_app');

        $this->assertSame('set -o pipefail; '.self::lines()->sitesPgsqlCopy('shop_app', 'stage_app'), $recorded[0][2]);
        $this->assertContains('GRANT "stage_app:owner" TO "stage_app:load"', $server->sql());
        $this->assertContains('ALTER ROLE "stage_app:load" NOLOGIN PASSWORD NULL', $server->sql());
        $this->assertContains('REVOKE "stage_app:owner" FROM "stage_app:load"', $server->sql());
    }

    public function test_an_invalid_database_name_is_refused(): void
    {
        $recorded = [];
        $pgsql = new Pgsql($this->recordingSystem($recorded, successful: true));

        $this->expectExceptionMessage('Invalid database name');

        $pgsql->dumpToGzip('bad;name', '/tmp/x.sql.gz');
    }

    public function test_a_replace_puts_back_what_each_user_held(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $system = $this->recordingSystem($recorded, successful: true);
        $pgsql = new Pgsql($system, fn (string $database): \PDO => $server->pgsql()->connection($database));
        $pgsql->databases()->createDatabase('shop_app');
        $pgsql->privileges()->updatePrivileges('shop_rw', 'shop_app', 'ALL PRIVILEGES');
        $pgsql->privileges()->updatePrivileges('shop_ro', 'shop_app', 'SELECT');

        $pgsql->replaceFromGzip('shop_app', '/tmp/shop_app.sql.gz', ['shop_rw', 'shop_ro', 'shop_none']);

        $this->assertContains('DROP DATABASE IF EXISTS "shop_app" WITH (FORCE)', $server->sql());
        $this->assertCount(1, $recorded);
        $this->assertSame(
            ['shop_rw' => 'ALL PRIVILEGES', 'shop_ro' => 'SELECT'],
            $pgsql->privileges()->onDatabase('shop_app', ['shop_rw', 'shop_ro', 'shop_none'])
        );
        $this->assertSame('shop_app:owner', $server->roleSettings['shop_app']['shop_rw']);
    }

    private static function lines(): RootEngineComposeLines
    {
        return Privileged::engineComposeLines('/opt/panelalpha/shared-hosting');
    }

    /**
     * @param  list<list<string>>  $recorded
     */
    private function recordingSystem(array &$recorded, bool $successful, string $tail = ''): System
    {
        return new class($recorded, $successful, $tail) extends System
        {
            /** @param list<list<string>> $recorded */
            public function __construct(private array &$recorded, private bool $successful, private string $tail) {}

            public function engineDirPath(): string
            {
                return '/opt/panelalpha/shared-hosting';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? $cmd : [$cmd];
                $this->recorded[] = $argv;
                $output = str_contains($argv[2] ?? '', 'tail -n 20') ? $this->tail : '';

                return new class($this->successful, $output) extends Process
                {
                    public function __construct(private bool $ok, private string $out)
                    {
                        parent::__construct(['true']);
                    }

                    public function isSuccessful(): bool
                    {
                        return $this->ok;
                    }

                    public function getErrorOutput(): string
                    {
                        return $this->ok ? '' : 'boom';
                    }

                    public function getOutput(): string
                    {
                        return $this->out;
                    }
                };
            }
        };
    }
}
