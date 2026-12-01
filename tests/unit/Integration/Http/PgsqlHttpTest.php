<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\RenamePgsqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\Support\PgsqlFeature;
use App\System;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * /projects/{username}/pgsql/...: the PostgreSQL counterpart of the MySQL
 * endpoints, the same shapes, prefixes, limits and refusals, against a fake
 * server that keeps what the endpoints asked it for.
 */
class PgsqlHttpTest extends TestCase
{
    use InMemoryDatabase;

    private FakePgsqlServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        $this->server = new FakePgsqlServer;
        $this->app->instance(System::class, $this->server->system());
        $this->switchPgsql(true);
        $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
    }

    public function test_while_postgresql_is_off_every_endpoint_refuses_and_names_the_switch(): void
    {
        $this->switchPgsql(false);
        $calls = [
            ['GET', '/api/projects/shop/pgsql/databases'],
            ['POST', '/api/projects/shop/pgsql/databases'],
            ['GET', '/api/projects/shop/pgsql/databases/app'],
            ['DELETE', '/api/projects/shop/pgsql/databases/app'],
            ['PUT', '/api/projects/shop/pgsql/databases/app/rename'],
            ['GET', '/api/projects/shop/pgsql/users'],
            ['POST', '/api/projects/shop/pgsql/users'],
            ['GET', '/api/projects/shop/pgsql/users/web'],
            ['DELETE', '/api/projects/shop/pgsql/users/web'],
            ['PUT', '/api/projects/shop/pgsql/users/web/rename'],
            ['PUT', '/api/projects/shop/pgsql/users/web/change-password'],
            ['GET', '/api/projects/shop/pgsql/privileges/web/app'],
            ['PUT', '/api/projects/shop/pgsql/privileges/web/app'],
            ['DELETE', '/api/projects/shop/pgsql/privileges/web/app'],
            ['GET', '/api/projects/shop/pgsql/server-info'],
            ['GET', '/api/users/shop/pgsql/databases'],
            ['GET', '/api/projects/nobody/pgsql/databases'],
        ];

        foreach ($calls as [$method, $uri]) {
            $this->json($method, $uri, ['name' => 'x', 'password' => 'Sup3rSecret', 'privileges' => 'SELECT'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'pgsql_not_enabled')
                ->assertJsonPath('problems.0.hints.0.action', 'enable_pgsql')
                ->assertJsonPath('problems.0.hints.0.command', 'pae pgsql:enable');
        }
        $this->assertSame([], $this->server->statements);
    }

    public function test_a_database_is_created_with_the_project_prefix(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])
            ->assertCreated()
            ->assertJsonPath('data.database', 'shop_app');

        $this->assertArrayHasKey('shop_app', $this->server->databases);
        $this->assertSame(['shop_app'], User::findByUsernameOrFail('shop')->pgsqlDatabases()->pluck('database')->all());
    }

    public function test_the_list_carries_each_database_size(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();

        $this->getJson('/api/projects/shop/pgsql/databases')
            ->assertOk()
            ->assertJsonPath('data.0.database', 'shop_app')
            ->assertJsonPath('data.0.size_bytes', 4096);
    }

    public function test_the_limit_is_enforced(): void
    {
        $user = User::findByUsernameOrFail('shop');
        $user->setPgsqlDatabasesLimit(1);
        $user->save();

        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'one'])->assertCreated();
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'two'])
            ->assertStatus(422)
            ->assertJsonPath('error_type', 'pgsql_databases_limit_reached');

        $this->assertArrayNotHasKey('shop_two', $this->server->databases);
    }

    public function test_the_mysql_limit_does_not_count_postgresql_databases(): void
    {
        $user = User::findByUsernameOrFail('shop');
        $user->setMysqlDatabasesLimit(0);
        $user->save();

        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();
    }

    public function test_reserved_taken_and_overlong_names_are_refused(): void
    {
        $this->makeUser('pg', ['mysql_prefix' => '']);
        $this->postJson('/api/projects/pg/pgsql/databases', ['name' => 'template1'])
            ->assertStatus(422)->assertJsonPath('problems.0.code', 'reserved_name');

        $this->server->databases['shop_elsewhere'] = true;
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'elsewhere'])
            ->assertStatus(422)->assertJsonPath('problems.0.code', 'name_taken');

        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => str_repeat('a', 55)])
            ->assertStatus(422)->assertJsonPath('problems.0.code', 'name_too_long');

        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'bad name'])
            ->assertStatus(422);
    }

    public function test_deleting_a_database_drops_it_and_its_row(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();

        $this->deleteJson('/api/projects/shop/pgsql/databases/app')->assertOk();

        $this->assertArrayNotHasKey('shop_app', $this->server->databases);
        $this->assertSame(0, User::findByUsernameOrFail('shop')->pgsqlDatabases()->count());
    }

    public function test_an_unknown_database_is_not_found(): void
    {
        $this->getJson('/api/projects/shop/pgsql/databases/missing')->assertNotFound();
        $this->deleteJson('/api/projects/shop/pgsql/databases/missing')->assertNotFound();
        $this->getJson('/api/projects/nobody/pgsql/databases')->assertNotFound();
    }

    public function test_a_rename_is_queued_with_its_task(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'old'])->assertCreated();

        $this->putJson('/api/projects/shop/pgsql/databases/old/rename', ['name' => 'new'])
            ->assertStatus(202)
            ->assertJsonPath('data.details.action', 'pgsql_database_rename')
            ->assertJsonPath('data.details.from', 'shop_old')
            ->assertJsonPath('data.details.to', 'shop_new');

        Queue::assertPushed(RenamePgsqlDatabase::class, static fn (RenamePgsqlDatabase $job): bool => $job->from === 'shop_old' && $job->to === 'shop_new');
    }

    public function test_a_rename_of_a_busy_project_is_refused(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'old'])->assertCreated();
        Task::start(jobType: 'App\\Jobs\\RebuildProject', queue: 'default', username: 'shop')->markRunning();

        $this->putJson('/api/projects/shop/pgsql/databases/old/rename', ['name' => 'new'])->assertStatus(409);

        Queue::assertNothingPushed();
    }

    public function test_the_rename_job_renames_the_database_and_its_row(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'old'])->assertCreated();

        (new RenamePgsqlDatabase('shop', 'shop_old', 'shop_new'))->handle();

        $this->assertArrayHasKey('shop_new', $this->server->databases);
        $this->assertArrayNotHasKey('shop_old', $this->server->databases);
        $this->assertSame(['shop_new'], User::findByUsernameOrFail('shop')->pgsqlDatabases()->pluck('database')->all());
    }

    public function test_a_user_is_created_listed_and_given_privileges(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();
        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'web', 'password' => 'Sup3rSecret'])
            ->assertCreated()
            ->assertJsonPath('data.user', 'shop_web');

        $this->putJson('/api/projects/shop/pgsql/privileges/web/app', ['privileges' => 'ALL PRIVILEGES'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->getJson('/api/projects/shop/pgsql/privileges/web/app')
            ->assertOk()
            ->assertJsonPath('data', 'ALL PRIVILEGES');
        $this->getJson('/api/projects/shop/pgsql/users')
            ->assertOk()
            ->assertJsonPath('data.0.user', 'shop_web')
            ->assertJsonPath('data.0.databases', ['shop_app']);
        $this->assertSame('Sup3rSecret', $this->server->roles['shop_web']['password']);
    }

    public function test_unknown_privileges_are_refused(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();
        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'web', 'password' => 'Sup3rSecret'])->assertCreated();

        $this->putJson('/api/projects/shop/pgsql/privileges/web/app', ['privileges' => 'SELECT,SUPERUSER'])
            ->assertStatus(422);
        $this->putJson('/api/projects/shop/pgsql/privileges/web/app', ['privileges' => 'SELECT, INSERT'])
            ->assertOk();
        $this->getJson('/api/projects/shop/pgsql/privileges/web/app')->assertJsonPath('data', 'SELECT, INSERT');
    }

    public function test_privileges_are_revoked(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();
        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'web', 'password' => 'Sup3rSecret'])->assertCreated();
        $this->putJson('/api/projects/shop/pgsql/privileges/web/app', ['privileges' => 'ALL PRIVILEGES'])->assertOk();

        $this->deleteJson('/api/projects/shop/pgsql/privileges/web/app')->assertOk();

        $this->getJson('/api/projects/shop/pgsql/privileges/web/app')->assertJsonPath('data', '');
    }

    public function test_a_user_name_taken_on_the_server_or_reserved_is_refused(): void
    {
        $this->server->roles['shop_taken'] = ['login' => true, 'password' => null];

        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'taken', 'password' => 'Sup3rSecret'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->makeUser('pg', ['mysql_prefix' => '']);
        $this->postJson('/api/projects/pg/pgsql/users', ['name' => 'postgres', 'password' => 'Sup3rSecret'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'short', 'password' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_a_user_is_renamed_and_its_password_changed(): void
    {
        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'web', 'password' => 'Sup3rSecret'])->assertCreated();

        $this->putJson('/api/projects/shop/pgsql/users/web/rename', ['name' => 'api'])
            ->assertOk()
            ->assertJsonPath('data.user', 'shop_api');
        $this->putJson('/api/projects/shop/pgsql/users/api/change-password', ['password' => 'An0therSecret'])
            ->assertOk();

        $this->assertArrayNotHasKey('shop_web', $this->server->roles);
        $this->assertSame('An0therSecret', $this->server->roles['shop_api']['password']);
        $this->getJson('/api/projects/shop/pgsql/users/web')->assertNotFound();
    }

    public function test_a_deleted_user_is_gone_from_the_server_and_the_panel(): void
    {
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();
        $this->postJson('/api/projects/shop/pgsql/users', ['name' => 'web', 'password' => 'Sup3rSecret'])->assertCreated();

        $this->deleteJson('/api/projects/shop/pgsql/users/web')->assertOk();

        $this->assertArrayNotHasKey('shop_web', $this->server->roles);
        $this->assertContains('REASSIGN OWNED BY "shop_web" TO "shop_app:owner"', $this->server->sql());
        $this->assertSame(0, User::findByUsernameOrFail('shop')->pgsqlUsers()->count());
    }

    public function test_the_server_info_names_the_pinned_host(): void
    {
        config(['env.USERS_PGSQL_HOST' => null]);

        $this->getJson('/api/projects/shop/pgsql/server-info')
            ->assertOk()
            ->assertJsonPath('data.host', 'database-pgsql.shared-hosting.palocal')
            ->assertJsonPath('data.port', '5432');
    }

    private function switchPgsql(bool $on): void
    {
        $this->app->instance(PgsqlFeature::class, new class($on) extends PgsqlFeature
        {
            public function __construct(private bool $on) {}

            public function enabled(): bool
            {
                return $this->on;
            }
        });
    }

    public function test_usage_counts_postgresql_databases_against_their_own_limit(): void
    {
        $user = User::findByUsernameOrFail('shop');
        $user->setPgsqlDatabasesLimit(3);
        $user->save();
        $this->postJson('/api/projects/shop/pgsql/databases', ['name' => 'app'])->assertCreated();

        $this->assertSame(1, User::query()->withCount('pgsqlDatabases')->where('username', 'shop')->first()?->pgsql_databases_count);
        $this->assertSame(3, User::findByUsernameOrFail('shop')->getPgsqlDatabasesLimit());
    }
}
