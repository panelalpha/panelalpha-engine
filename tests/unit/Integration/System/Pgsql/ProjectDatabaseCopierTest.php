<?php

namespace Tests\Integration\System\Pgsql;

use App\Models\User;
use App\System;
use App\System\Services\Pgsql;
use App\System\Services\Pgsql\ProjectDatabaseCopier;
use Symfony\Component\Process\Process;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A staging copy gets every PostgreSQL database and user of the source under
 * its own prefix; a push replaces the target's databases under a rollback
 * dump, and a failed push puts them back.
 */
class ProjectDatabaseCopierTest extends TestCase
{
    use InMemoryDatabase;

    private FakePgsqlServer $server;

    /** @var list<string> */
    private array $scripts = [];

    private Pgsql $pgsql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->server = new FakePgsqlServer;
        $this->pgsql = $this->server->pgsql($this->recordingSystem());
    }

    public function test_a_copy_carries_databases_users_passwords_and_privileges_under_the_new_prefix(): void
    {
        $live = $this->projectWith('shop', ['shop_app'], ['shop_web']);
        $this->pgsql->privileges()->updatePrivileges('shop_web', 'shop_app', 'ALL PRIVILEGES');
        $this->server->roles['shop_web']['password'] = 'SCRAM-SHA-256$4096:c2FsdA==$a:b';
        $staging = $this->makeUser('stage', ['mysql_prefix' => 'stage_']);
        $lines = [];

        $copied = (new ProjectDatabaseCopier($this->pgsql))->copyProjectDatabases($live, $staging, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(['shop_app' => 'stage_app'], $copied);
        $this->assertArrayHasKey('stage_app', $this->server->databases);
        $this->assertSame('SCRAM-SHA-256$4096:c2FsdA==$a:b', $this->server->roles['stage_web']['password']);
        $this->assertSame(['stage_app' => 'ALL PRIVILEGES'], $this->pgsql->privileges()->showPrivileges('stage_web', ['stage_app']));
        $this->assertSame(['stage_app'], $staging->pgsqlDatabases()->pluck('database')->all());
        $this->assertSame(['stage_web'], $staging->pgsqlUsers()->pluck('user')->all());
        $this->assertStringEndsWith('compose.sitesPgsqlCopy -- /opt/panelalpha/shared-hosting shop_app stage_app', $this->scripts[0]);
        $this->assertSame(['Copying PostgreSQL database shop_app to stage_app', 'Copying PostgreSQL user shop_web to stage_web'], $lines);
    }

    public function test_the_names_a_copy_gives_are_known_before_it_runs_and_are_the_ones_it_creates(): void
    {
        $live = $this->projectWith('shop', ['shop_shop'], ['shop_web']);
        $staging = $this->makeUser('stage', ['mysql_prefix' => 'stage_']);

        $names = ProjectDatabaseCopier::namesInCopy($live, $staging);
        $copied = (new ProjectDatabaseCopier($this->pgsql))->copyProjectDatabases($live, $staging, static function (string $line): void {});

        $this->assertSame(['shop_shop' => 'stage_shop'], $names->pgsqlDatabases);
        $this->assertSame(['shop_web' => 'stage_web'], $names->pgsqlUsers);
        $this->assertSame($names->pgsqlDatabases, $copied);
        $this->assertSame(['stage_web'], $staging->pgsqlUsers()->pluck('user')->all());
    }

    public function test_a_push_replaces_an_owned_database_under_its_rollback_dump_and_keeps_its_grants(): void
    {
        $staging = $this->projectWith('stage', ['stage_app'], []);
        $live = $this->projectWith('shop', ['shop_app'], ['shop_ro']);
        $this->pgsql->privileges()->updatePrivileges('shop_ro', 'shop_app', 'SELECT');
        $rollbacks = [];
        $created = [];

        $warnings = (new ProjectDatabaseCopier($this->pgsql))->pushInto($staging, $live, '/home/shop/.pre-push-db', $rollbacks, $created);

        $this->assertSame([], $warnings);
        $this->assertSame(['shop_app' => '/home/shop/.pre-push-db/pgsql-shop_app.sql.gz'], $rollbacks);
        $this->assertSame([], $created);
        $this->assertStringContainsString('compose.sitesPgsqlDump -- /opt/panelalpha/shared-hosting shop_app | gzip', $this->scripts[0]);
        $this->assertContains('DROP DATABASE IF EXISTS "shop_app" WITH (FORCE)', $this->server->sql());
        $this->assertStringEndsWith('compose.sitesPgsqlCopy -- /opt/panelalpha/shared-hosting stage_app shop_app', $this->scripts[2]);
        $this->assertSame(['shop_app' => 'SELECT'], $this->pgsql->privileges()->showPrivileges('shop_ro', ['shop_app']));
    }

    public function test_a_database_the_target_lacks_is_created_and_dropped_again_when_the_push_fails(): void
    {
        $staging = $this->projectWith('stage', ['stage_extra'], []);
        $live = $this->projectWith('shop', [], []);
        $rollbacks = [];
        $created = [];
        $copier = new ProjectDatabaseCopier($this->pgsql);

        $warnings = $copier->pushInto($staging, $live, '/home/shop/.pre-push-db', $rollbacks, $created);
        $this->assertSame(['shop_extra'], $created);
        $this->assertCount(1, $warnings);

        $this->assertSame([], $copier->restorePush($rollbacks, $created, $live));
        $this->assertArrayNotHasKey('shop_extra', $this->server->databases);
        $this->assertSame(0, $live->pgsqlDatabases()->count());
    }

    public function test_names_that_would_not_fit_the_new_prefix_are_reported(): void
    {
        $long = 'shop_'.str_repeat('a', 50);
        $live = $this->projectWith('shop', [$long], ['shop_'.str_repeat('u', 58)]);

        $problems = ProjectDatabaseCopier::nameProblems($live, 'a_much_longer_prefix_', 'new_username');

        $this->assertSame(['database_name_too_long', 'database_user_name_too_long'], array_column($problems, 'code'));
    }

    /**
     * @param  list<string>  $databases
     * @param  list<string>  $users
     */
    private function projectWith(string $username, array $databases, array $users): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        foreach ($databases as $database) {
            $this->pgsql->databases()->createDatabase($database);
            $user->pgsqlDatabases()->create(['database' => $database]);
        }
        foreach ($users as $name) {
            $this->pgsql->users()->createUser($name, 'password1');
            $user->pgsqlUsers()->create(['user' => $name]);
        }

        return $user->refresh();
    }

    private function recordingSystem(): System
    {
        $scripts = &$this->scripts;

        return new class($scripts) extends System
        {
            /** @param list<string> $scripts */
            public function __construct(private array &$scripts) {}

            public function engineDirPath(): string
            {
                return '/opt/panelalpha/shared-hosting';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $script = is_array($cmd) ? (string) ($cmd[2] ?? '') : $cmd;
                $this->scripts[] = $script;
                $out = str_contains($script, 'tail -n 20') ? "-- PostgreSQL database dump complete\n" : '';

                return new class($out) extends Process
                {
                    public function __construct(private string $out)
                    {
                        parent::__construct(['true']);
                    }

                    public function isSuccessful(): bool
                    {
                        return true;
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
