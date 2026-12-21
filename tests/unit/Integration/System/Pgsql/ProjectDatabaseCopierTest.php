<?php

namespace Tests\Integration\System\Pgsql;

use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System;
use App\System\Services\Pgsql;
use App\System\Services\Pgsql\ProjectDatabaseCopier;
use App\System\Services\Pgsql\ProjectDatabases;
use App\System\Services\Pgsql\ProjectUsers;
use Symfony\Component\Process\Process;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A staging copy gets every PostgreSQL database and user of the source under
 * its own prefix; a push replaces the target's databases under a rollback
 * dump, under the names the target renamed them to, and a failed push puts
 * them back.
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

    public function test_a_rename_keeps_every_name_the_database_and_role_had(): void
    {
        $live = $this->projectWith('live', ['live_app'], ['live_web']);

        $this->renameDatabase($live, 'live_app', 'live_mid');
        $this->renameDatabase($live, 'live_mid', 'live_prod');
        $this->renameUser($live, 'live_web', 'live_admin');

        $this->assertSame([PgsqlDatabase::RENAMED_FROM => ['live_app', 'live_mid']], $live->pgsqlDatabases()->sole()->getDetails());
        $this->assertSame([PgsqlUser::RENAMED_FROM => ['live_web']], $live->pgsqlUsers()->sole()->getDetails());
    }

    public function test_a_push_lands_on_the_database_and_role_the_target_renamed(): void
    {
        $staging = $this->projectWith('stage', ['stage_app'], ['stage_web']);
        $live = $this->projectWith('live', ['live_app'], ['live_web']);
        $this->pgsql->privileges()->updatePrivileges('live_web', 'live_app', 'ALL PRIVILEGES');
        $this->renameDatabase($live, 'live_app', 'live_prod');
        $this->renameUser($live, 'live_web', 'live_admin');
        $rollbacks = [];
        $created = [];

        $warnings = (new ProjectDatabaseCopier($this->pgsql))->pushInto($staging, $live->refresh(), '/home/live/.pre-push-db', $rollbacks, $created);

        $this->assertSame(['stage_app' => 'live_prod'], ProjectDatabaseCopier::pushedNames($staging, $live));
        $this->assertSame(['stage_web' => 'live_admin'], ProjectDatabaseCopier::pushedUsers($staging, $live));
        $this->assertSame([], $warnings);
        $this->assertSame([], $created);
        $this->assertSame(['live_prod' => '/home/live/.pre-push-db/pgsql-live_prod.sql.gz'], $rollbacks);
        $this->assertArrayNotHasKey('live_app', $this->server->databases);
        $this->assertSame(['live_prod'], $live->pgsqlDatabases()->pluck('database')->all());
        $this->assertSame(['live_prod' => 'ALL PRIVILEGES'], $this->pgsql->privileges()->showPrivileges('live_admin', ['live_prod']));
    }

    public function test_a_never_renamed_database_and_role_are_pushed_onto_their_mapped_names(): void
    {
        $staging = $this->projectWith('stage', ['stage_app', 'stage_new'], ['stage_web', 'stage_gone']);
        $live = $this->projectWith('live', ['live_app'], ['live_web']);

        $this->assertSame(['stage_app' => 'live_app', 'stage_new' => 'live_new'], ProjectDatabaseCopier::pushedNames($staging, $live));
        $this->assertSame(['stage_web' => 'live_web'], ProjectDatabaseCopier::pushedUsers($staging, $live));
    }

    public function test_a_name_the_target_has_again_keeps_its_own_push(): void
    {
        $staging = $this->projectWith('stage', ['stage_app'], ['stage_web']);
        $live = $this->projectWith('live', ['live_app'], ['live_web']);
        $this->renameDatabase($live, 'live_app', 'live_prod');
        $this->renameUser($live, 'live_web', 'live_admin');
        $this->addDatabase($live, 'live_app');
        $this->addUser($live, 'live_web');

        $this->assertSame(['stage_app' => 'live_app'], ProjectDatabaseCopier::pushedNames($staging, $live));
        $this->assertSame(['stage_web' => 'live_web'], ProjectDatabaseCopier::pushedUsers($staging, $live));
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
            $this->addDatabase($user, $database);
        }
        foreach ($users as $name) {
            $this->addUser($user, $name);
        }

        return $user->refresh();
    }

    private function addDatabase(User $user, string $database): void
    {
        $this->pgsql->databases()->createDatabase($database);
        $user->pgsqlDatabases()->create(['database' => $database]);
    }

    private function addUser(User $user, string $name): void
    {
        $this->pgsql->users()->createUser($name, 'password1');
        $user->pgsqlUsers()->create(['user' => $name]);
    }

    private function renameDatabase(User $user, string $from, string $to): void
    {
        (new ProjectDatabases($this->server->system()))->renameByName($user->username, $from, $to);
    }

    private function renameUser(User $user, string $from, string $to): void
    {
        $row = $user->pgsqlUsers()->getQuery()->where('user', $from)->sole();
        (new ProjectUsers($this->server->system()))->rename($user, $row, $to);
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
