<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A project's MySQL users sign in to the database server directly, past the web server and the API: a suspended
 * project's users kept reading and writing its databases. A suspend locks them and ends their sessions, an unsuspend
 * unlocks them, and a user made, renamed or given a new password meanwhile is locked like the others.
 */
class ProjectSuspendLocksMysqlUsersHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PASSWORD = 'Xk9mQ2vL7pR4zT8w';

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);

        $alice = $this->makeUser('alice', ['UID' => 1001, 'GID' => 1001, 'template' => 'default', 'mysql_prefix' => 'alice_']);
        $alice->mysqlUsers()->create(['user' => 'alice_wp']);
        $alice->mysqlUsers()->create(['user' => 'alice_app']);

        $this->mysql = new RecordingMysql;
        $this->app->instance(System::class, new class($this->mysql) extends FileLoginsSystem
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->app->instance(SiteDatabase::class, new class extends SiteDatabase
        {
            public function nameOf(User $user): ?string
            {
                return null;
            }

            public function userOf(User $user): ?string
            {
                return null;
            }
        });
    }

    public function test_a_suspend_locks_every_mysql_user_and_ends_its_sessions_and_an_unsuspend_unlocks_them(): void
    {
        $this->putJson('/api/projects/alice/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->assertSame([
            ['lockUser', 'alice_wp'],
            ['killSessions', 'alice_wp'],
            ['lockUser', 'alice_app'],
            ['killSessions', 'alice_app'],
        ], $this->logins());

        $this->mysql->calls->exchangeArray([]);
        $this->putJson('/api/projects/alice/unsuspend')->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame([['unlockUser', 'alice_wp'], ['unlockUser', 'alice_app']], $this->logins());
    }

    public function test_a_user_made_renamed_or_given_a_new_password_while_suspended_stays_locked(): void
    {
        $this->putJson('/api/projects/alice/suspend')->assertOk();

        $this->mysql->calls->exchangeArray([]);
        $this->postJson('/api/projects/alice/mysql/users', ['name' => 'extra', 'password' => self::PASSWORD])->assertSuccessful();
        $this->assertSame([['lockUser', 'alice_extra'], ['killSessions', 'alice_extra']], $this->logins());

        $this->mysql->calls->exchangeArray([]);
        $this->putJson('/api/projects/alice/mysql/users/extra/rename', ['name' => 'other'])->assertOk();
        $this->assertSame([['lockUser', 'alice_other'], ['killSessions', 'alice_other']], $this->logins());

        $this->mysql->calls->exchangeArray([]);
        $this->putJson('/api/projects/alice/mysql/users/other/change-password', ['password' => self::PASSWORD.'x'])->assertOk();
        $this->assertContains(['lockUser', 'alice_other'], $this->logins());
    }

    /** An archive turns the file logins off and keeps the sites running, so their database users stay signed in. */
    public function test_a_running_project_leaves_its_mysql_users_unlocked(): void
    {
        $this->putJson('/api/projects/alice/file-logins/disable')->assertOk();
        $this->postJson('/api/projects/alice/mysql/users', ['name' => 'extra', 'password' => self::PASSWORD])->assertSuccessful();

        $this->assertSame([], array_filter($this->logins(), static fn (array $call): bool => $call[0] === 'lockUser'));
    }

    /** @return list<list<string>> the lock, unlock and session calls, in order */
    private function logins(): array
    {
        return array_values(array_filter(
            $this->mysql->recorded(),
            static fn (array $call): bool => in_array($call[0], ['lockUser', 'unlockUser', 'killSessions'], true),
        ));
    }
}
