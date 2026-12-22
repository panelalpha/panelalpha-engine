<?php

namespace Tests\Integration\System\Pgsql;

use App\System;
use App\System\Privileged;
use App\System\Privileged\RootEngineComposeLines;
use App\System\Services\Pgsql;
use Symfony\Component\Process\Process;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Dumps, restores and copies are root broker actions run inside sites-pgsql,
 * whose client tools match its server; what they run there, a dump without
 * owners or grants and a restore as the database's owner role, is the broker's
 * and its own tests pin it.
 */
class PgsqlDumpRestoreTest extends TestCase
{
    use InMemoryDatabase;

    private const GIVEN_TO_DUMP = [
        'ALTER ROLE "shop_app:load" LOGIN BYPASSRLS PASSWORD NULL',
        'GRANT CONNECT ON DATABASE "shop_app" TO "shop_app:load"',
        'GRANT "shop_app:owner" TO "shop_app:load" WITH INHERIT TRUE, SET TRUE',
    ];

    private const GIVEN_TO_LOAD = [
        'ALTER ROLE "shop_app:load" LOGIN NOBYPASSRLS PASSWORD NULL',
        'GRANT CONNECT ON DATABASE "shop_app" TO "shop_app:load"',
        'GRANT "shop_app:owner" TO "shop_app:load" WITH INHERIT FALSE, SET TRUE',
    ];

    private const TAKEN_BACK = [
        'ALTER ROLE "shop_app:load" NOLOGIN NOBYPASSRLS PASSWORD NULL',
        'REVOKE "shop_app:owner" FROM "shop_app:load"',
        'REVOKE CONNECT ON DATABASE "shop_app" FROM "shop_app:load"',
    ];

    public function test_the_dump_is_asked_of_the_broker_and_checked_for_its_trailer(): void
    {
        $recorded = [];
        $pgsql = $this->pgsqlOn(new FakePgsqlServer, $this->recordingSystem($recorded, successful: true, tail: "--\n-- PostgreSQL database dump complete\n--\n\n\\unrestrict Z2jzN74pvD8x2dgj\n\n"));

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
        $pgsql = $this->pgsqlOn(new FakePgsqlServer, $this->recordingSystem($recorded, successful: true, tail: "COPY public.t (id) FROM stdin;\n1\n"));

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
        $this->assertSame([...self::GIVEN_TO_LOAD, ...self::TAKEN_BACK], self::afterClearing($server, 'shop_app'));
    }

    public function test_a_copy_streams_one_database_into_the_other(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $pgsql = new Pgsql($this->recordingSystem($recorded, successful: true), fn (string $db): \PDO => $server->pgsql()->connection($db));
        $pgsql->databases()->createDatabase('stage_app');

        $pgsql->copyDatabase('shop_app', 'stage_app');

        $this->assertSame('set -o pipefail; '.self::lines()->sitesPgsqlCopy('shop_app', 'stage_app'), $recorded[0][2]);
        $this->assertSame([...self::GIVEN_TO_DUMP, ...self::TAKEN_BACK], self::afterClearing($server, 'shop_app'), 'the source is read as its own load role');
        $this->assertSame(
            str_replace('shop_app', 'stage_app', [...self::GIVEN_TO_LOAD, ...self::TAKEN_BACK]),
            self::afterClearing($server, 'stage_app'),
            'the target is filled without a way past row security'
        );
    }

    public function test_the_dump_reads_the_database_as_its_load_role_only_while_it_runs(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $during = [];
        $system = $this->recordingSystem($recorded, successful: true, tail: "-- PostgreSQL database dump complete\n", onRun: function (array $argv) use ($server, &$during): void {
            $during[] = isset($server->members['shop_app:owner']['shop_app:load']);
        });
        $pgsql = $this->pgsqlOn($server, $system);
        $pgsql->databases()->createDatabase('shop_app');

        $pgsql->dumpToGzip('shop_app', '/tmp/shop_app.sql.gz');

        $this->assertSame([...self::GIVEN_TO_DUMP, ...self::TAKEN_BACK], self::afterClearing($server, 'shop_app'));
        $this->assertSame([true, false], $during, 'the role is the owner\'s member while pg_dump runs, and no longer when the dump is checked');
        $this->assertArrayNotHasKey('shop_app:load', $server->members['shop_app:owner'] ?? []);
    }

    public function test_a_failed_dump_still_takes_the_load_role_back(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $pgsql = $this->pgsqlOn($server, $this->recordingSystem($recorded, successful: false));
        $pgsql->databases()->createDatabase('shop_app');

        try {
            $pgsql->dumpToGzip('shop_app', '/tmp/shop_app.sql.gz');
            $this->fail('the dump should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('pg_dump failed', $e->getMessage());
        }

        $this->assertSame([...self::GIVEN_TO_DUMP, ...self::TAKEN_BACK], self::afterClearing($server, 'shop_app'));
    }

    public function test_the_rights_of_a_dump_that_died_are_taken_away_before_a_restore_runs(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $pgsql = $this->pgsqlOn($server, $this->recordingSystem($recorded, successful: true));
        $pgsql->databases()->createDatabase('shop_app');
        $server->members['shop_app:owner']['shop_app:load'] = true;
        $server->members['shop_web']['shop_app:load'] = true;

        $pgsql->restoreFromGzip('shop_app', '/tmp/shop_app.sql.gz');

        $this->assertSame([
            'ALTER ROLE "shop_app:load" NOLOGIN NOBYPASSRLS PASSWORD NULL',
            'REVOKE "shop_app:owner" FROM "shop_app:load"',
            'REVOKE "shop_web" FROM "shop_app:load"',
            'REVOKE CONNECT ON DATABASE "shop_app" FROM "shop_app:load"',
            ...self::GIVEN_TO_LOAD,
            ...self::TAKEN_BACK,
        ], self::onLoadRole($server, 'shop_app'));
    }

    public function test_a_grant_that_fails_half_way_is_taken_back(): void
    {
        $server = new FakePgsqlServer;
        $recorded = [];
        $pgsql = $this->pgsqlOn($server, $this->recordingSystem($recorded, successful: true));
        $pgsql->databases()->createDatabase('shop_app');
        $server->failOn = 'GRANT "shop_app:owner" TO "shop_app:load"';

        try {
            $pgsql->dumpToGzip('shop_app', '/tmp/shop_app.sql.gz');
            $this->fail('the grant should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refused by the test', $e->getMessage());
        }

        $sql = self::onLoadRole($server, 'shop_app');
        $this->assertContains('ALTER ROLE "shop_app:load" LOGIN BYPASSRLS PASSWORD NULL', $sql);
        $this->assertSame(
            ['ALTER ROLE "shop_app:load" NOLOGIN NOBYPASSRLS PASSWORD NULL', 'REVOKE CONNECT ON DATABASE "shop_app" FROM "shop_app:load"'],
            array_slice($sql, -2)
        );
    }

    public function test_the_dump_also_reads_what_the_projects_own_users_own_but_joins_no_other_projects_role(): void
    {
        $this->bootInMemoryDatabase();
        foreach (['shop', 'bob'] as $username) {
            $project = $this->makeUser($username);
            $project->pgsqlDatabases()->create(['database' => "{$username}_app"]);
            $project->pgsqlUsers()->create(['user' => "{$username}_web"]);
        }
        $server = new FakePgsqlServer;
        $server->objectOwners['shop_app'] = ['shop_web', 'bob_web'];
        $recorded = [];
        $pgsql = $this->pgsqlOn($server, $this->recordingSystem($recorded, successful: true, tail: "-- PostgreSQL database dump complete\n"));
        $pgsql->databases()->createDatabase('shop_app');

        $pgsql->dumpToGzip('shop_app', '/tmp/shop_app.sql.gz');

        $sql = implode("\n", self::onLoadRole($server, 'shop_app'));
        $this->assertStringContainsString('GRANT "shop_web" TO "shop_app:load" WITH INHERIT TRUE, SET FALSE', $sql);
        $this->assertStringContainsString('REVOKE "shop_web" FROM "shop_app:load"', $sql);
        $this->assertStringNotContainsString('bob_web', $sql);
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

    private function pgsqlOn(FakePgsqlServer $server, System $system): Pgsql
    {
        return new Pgsql($system, fn (string $db): \PDO => $server->pgsql()->connection($db));
    }

    /** @return list<string> every statement on $database's load role once it exists */
    private static function onLoadRole(FakePgsqlServer $server, string $database): array
    {
        return array_values(array_filter(
            $server->sql(),
            static fn (string $sql): bool => str_contains($sql, "\"{$database}:load\"") && ! str_starts_with($sql, 'DO ')
        ));
    }

    /** @return list<string> {@see onLoadRole()} after what a run that died could have left is taken away */
    private static function afterClearing(FakePgsqlServer $server, string $database): array
    {
        $sql = self::onLoadRole($server, $database);
        self::assertSame(
            ["ALTER ROLE \"{$database}:load\" NOLOGIN NOBYPASSRLS PASSWORD NULL", "REVOKE CONNECT ON DATABASE \"{$database}\" FROM \"{$database}:load\""],
            array_slice($sql, 0, 2)
        );

        return array_slice($sql, 2);
    }

    private static function lines(): RootEngineComposeLines
    {
        return Privileged::engineComposeLines('/opt/panelalpha/shared-hosting');
    }

    /**
     * @param  list<list<string>>  $recorded
     * @param  (\Closure(list<string>): void)|null  $onRun  called with each command as it runs
     */
    private function recordingSystem(array &$recorded, bool $successful, string $tail = '', ?\Closure $onRun = null): System
    {
        return new class($recorded, $successful, $tail, $onRun) extends System
        {
            /** @param list<list<string>> $recorded */
            public function __construct(private array &$recorded, private bool $successful, private string $tail, private ?\Closure $onRun) {}

            public function engineDirPath(): string
            {
                return '/opt/panelalpha/shared-hosting';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? $cmd : [$cmd];
                $this->recorded[] = $argv;
                if ($this->onRun !== null) {
                    ($this->onRun)($argv);
                }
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
