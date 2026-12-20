<?php

namespace Tests\Integration\Http;

use App\Auth\TokenAbilities;
use App\Exceptions\ProjectBusyException;
use App\Http\Controllers\UserController;
use App\Http\Middleware\Authenticate;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectDeleter;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\System;
use App\System\Services\Mysql;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PDOException;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/** PUT .../suspend, POST .../clone and DELETE /projects/{project} as the API answers them, with the host stood in. */
class ProjectSuspendCloneDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    public bool $reloaded = true;

    public ?\Throwable $mysqlFailure = null;

    /** @var list<bool> the keep_backups each delete was asked for */
    public array $keptBackups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->mysql = new RecordingMysql();
        $test = $this;
        $this->app->instance(System::class, new class($test, $this->mysql) extends System
        {
            public function __construct(private readonly ProjectSuspendCloneDeleteHttpTest $test, private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                if ($this->test->mysqlFailure !== null) {
                    throw $this->test->mysqlFailure;
                }

                return $this->recording;
            }

            public function rebuildDomains(): bool
            {
                return $this->test->reloaded;
            }

            public function rebuildProjectDomains(User $user): bool
            {
                return $this->test->reloaded;
            }
        });
        $this->makeUser('shop');
    }

    protected function tearDown(): void
    {
        PersonalAccessToken::flushEventListeners();
        parent::tearDown();
    }

    public function test_suspending_cuts_off_an_open_phpmyadmin_session_and_rebuilds_the_vhosts(): void
    {
        $this->mysql->existingUsers = ['sso_shop'];

        $this->putJson('/api/projects/shop/suspend')
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('reload_pending', false);

        $this->assertSame('suspended', User::findByUsernameOrFail('shop')->status);
        $calls = $this->mysql->recorded();
        $this->assertCount(2, $calls);
        $this->assertSame(['changeUserPassword', 'sso_shop'], array_slice($calls[0], 0, 2));
        $this->assertSame(27, strlen($calls[0][2]));
        // A query already running keeps its connection through a new password.
        $this->assertSame(['killSessions', 'sso_shop'], $calls[1]);
    }

    public function test_a_project_that_never_signed_in_to_phpmyadmin_has_no_password_to_rotate(): void
    {
        $this->reloaded = false;

        $this->putJson('/api/projects/shop/suspend')->assertOk()->assertJsonPath('reload_pending', true);

        $this->assertSame([], $this->mysql->recorded());
    }

    public function test_a_sites_db_that_cannot_be_reached_does_not_stop_the_suspend(): void
    {
        $this->mysqlFailure = new RuntimeException('Connection refused');
        Log::spy();

        $this->putJson('/api/projects/shop/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');

        Log::shouldHaveReceived('warning')->with('Could not rotate the phpMyAdmin SSO password of shop: Connection refused')->once();
    }

    public function test_a_clone_answers_the_copy_and_any_warnings_it_left(): void
    {
        $copy = $this->makeUser('shop2');
        $this->app->instance(ProjectCopier::class, new class($copy) extends ProjectCopier
        {
            public array $asked = [];

            public function __construct(private readonly User $copy) {}

            public function cloneNow(User $source, ?string $name, ?string $domain, bool $copyDatabases): array
            {
                $this->asked = [$source->username, $name, $domain, $copyDatabases];

                return [$this->copy, $name === 'shop2' ? ['The cron jobs were not copied.'] : []];
            }
        });

        $this->postJson('/api/projects/shop/clone', ['new_username' => 'shop2', 'copy_databases' => false])
            ->assertCreated()
            ->assertJsonPath('data.username', 'shop2')
            ->assertJsonPath('warnings', ['The cron jobs were not copied.']);
        $this->assertSame(['shop', 'shop2', null, false], app(ProjectCopier::class)->asked);

        $this->postJson('/api/projects/shop/clone')
            ->assertCreated()
            ->assertJsonMissingPath('warnings');
        $this->assertSame(['shop', null, null, true], app(ProjectCopier::class)->asked);
    }

    /** The API documents copy_databases as nullable with a default of true: null was refused with 422 as not a boolean. */
    public function test_a_clone_takes_a_null_copy_databases_as_the_default(): void
    {
        $copy = $this->makeUser('shop2');
        $this->app->instance(ProjectCopier::class, new class($copy) extends ProjectCopier
        {
            public ?bool $copyDatabases = null;

            public function __construct(private readonly User $copy) {}

            public function cloneNow(User $source, ?string $name, ?string $domain, bool $copyDatabases): array
            {
                $this->copyDatabases = $copyDatabases;

                return [$this->copy, []];
            }
        });

        $this->postJson('/api/projects/shop/clone', ['new_username' => 'shop2', 'copy_databases' => null])->assertCreated();

        $this->assertTrue(app(ProjectCopier::class)->copyDatabases);
    }

    /** A staging copy, made active, would serve a suspended site: refused with the 409 every suspended project answers. */
    public function test_a_staging_copy_of_a_suspended_project_is_refused_with_409(): void
    {
        $shop = User::findByUsernameOrFail('shop');
        $shop->status = 'suspended';
        $shop->save();

        $this->postJson('/api/projects/shop/staging', ['new_username' => 'shopstg'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.field', 'project')
            ->assertJsonPath('problems.0.code', 'project_suspended');

        $this->assertSame(0, User::query()->where('username', 'shopstg')->count());
    }

    private function deleterThrows(\Throwable $failure): void
    {
        $this->app->instance(UserController::class, new class($failure) extends UserController
        {
            public function __construct(private readonly \Throwable $failure) {}

            protected function projectDeleter(): ProjectDeleter
            {
                $failure = $this->failure;

                return new class($failure) extends ProjectDeleter
                {
                    public function __construct(private readonly \Throwable $failure) {}

                    public function delete(User $user, bool $keepBackups = false): array
                    {
                        throw $this->failure;
                    }
                };
            }
        });
    }

    public function test_a_refused_delete_is_answered_as_a_refusal_and_not_logged(): void
    {
        $this->deleterThrows(ProjectBusyException::lockHeld('shop'));
        Log::spy();

        $this->deleteJson('/api/projects/shop')->assertStatus(409);

        Log::shouldNotHaveReceived('warning');
        $this->assertNotNull(User::findByUsername('shop'));
    }

    public function test_a_failed_delete_is_logged_and_answered_as_an_error(): void
    {
        $this->deleterThrows(new RuntimeException('container would not stop'));
        Log::spy();

        $this->deleteJson('/api/projects/shop')->assertStatus(500);

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => $message === "Could not delete user 'shop': container would not stop"
        )->once();
    }

    public function test_a_delete_answers_the_project_it_removed(): void
    {
        $this->app->instance(UserController::class, new class extends UserController
        {
            protected function projectDeleter(): ProjectDeleter
            {
                return new class extends ProjectDeleter
                {
                    public function __construct() {}

                    public function delete(User $user, bool $keepBackups = false): array
                    {
                        $user->delete();

                        return [];
                    }
                };
            }
        });

        $this->deleteJson('/api/projects/shop')->assertOk()->assertJsonPath('data.username', 'shop');

        $this->assertNull(User::findByUsername('shop'));
    }

    public function test_a_delete_with_a_field_it_does_not_take_is_refused_and_deletes_nothing(): void
    {
        $this->deleterThrows(new RuntimeException('the delete must not run'));

        $this->deleteJson('/api/projects/shop', ['confirm' => 42])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'confirm')
            ->assertJsonPath('problems.0.code', 'unknown_field');
        $this->deleteJson('/api/projects/shop?keep_backup=1')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'keep_backup')
            ->assertJsonPath('problems.0.code', 'unknown_field');

        $this->assertNotNull(User::findByUsername('shop'));
    }

    public function test_a_delete_still_takes_keep_backups_in_the_body_or_the_query(): void
    {
        $test = $this;
        $this->app->instance(UserController::class, new class($test) extends UserController
        {
            public function __construct(private readonly ProjectSuspendCloneDeleteHttpTest $test) {}

            protected function projectDeleter(): ProjectDeleter
            {
                $test = $this->test;

                return new class($test) extends ProjectDeleter
                {
                    public function __construct(private readonly ProjectSuspendCloneDeleteHttpTest $test) {}

                    public function delete(User $user, bool $keepBackups = false): array
                    {
                        $this->test->keptBackups[] = $keepBackups;

                        return [];
                    }
                };
            }
        });

        $this->deleteJson('/api/projects/shop', ['keep_backups' => true])->assertOk();
        $this->deleteJson('/api/projects/shop?keep_backups=false')->assertOk();
        $this->deleteJson('/api/projects/shop')->assertOk();

        $this->assertSame([true, false, false], $this->keptBackups);
    }

    public function test_a_delete_whose_token_scope_cleanup_stays_locked_answers_the_project_it_removed(): void
    {
        Admin::rootAccount()->createToken('scoped', TokenAbilities::build(api: true, mcp: false, projects: ['shop']));
        PersonalAccessToken::updating(static function (): void {
            throw new QueryException('sqlite', 'update "personal_access_tokens"', [], new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
        });
        $this->app->instance(UserController::class, new class extends UserController
        {
            protected function projectDeleter(): ProjectDeleter
            {
                return new class extends ProjectDeleter
                {
                    protected function destroy(User $user, bool $keepBackups): array
                    {
                        $user->delete();

                        return [];
                    }
                };
            }
        });
        Sleep::fake();
        Log::spy();

        $this->deleteJson('/api/projects/shop')->assertOk()->assertJsonPath('data.username', 'shop');

        $this->assertNull(User::findByUsername('shop'));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_starts_with($message, "Could not forget the token scopes of deleted project 'shop': ")
        )->once();
    }
}
