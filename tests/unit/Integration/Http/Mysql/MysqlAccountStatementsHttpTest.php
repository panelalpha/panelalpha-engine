<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/** The MySQL database, user and privilege endpoints: the statement each one sends to sites-db, and the record it keeps. */
class MysqlAccountStatementsHttpTest extends TestCase
{
    use InMemoryDatabase;

    private User $shop;

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->mysql = new RecordingMysql;
        $mysql = $this->mysql;
        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        // These projects run no WordPress; MysqlSiteDatabaseDeleteHttpTest covers the one that does.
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

    public function test_databases_are_listed_with_their_size(): void
    {
        $this->shop->mysqlDatabases()->create(['database' => 'shop_main']);
        $this->mysql->sizes = ['shop_main' => 4096];

        $this->getJson('/api/projects/shop/mysql/databases')
            ->assertOk()
            ->assertJsonPath('data.0.database', 'shop_main')
            ->assertJsonPath('data.0.size_bytes', 4096);
    }

    public function test_a_database_is_created_with_the_project_prefix_and_recorded(): void
    {
        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'blog'])
            ->assertCreated()
            ->assertJsonPath('data.database', 'shop_blog');

        $this->assertSame([['createDatabase', 'shop_blog']], $this->mysql->recorded());
        $this->assertTrue(MysqlDatabase::query()->where('database', 'shop_blog')->exists());
    }

    public function test_a_database_created_meanwhile_is_refused_as_the_record_check_refuses_it(): void
    {
        $this->mysql->existingDatabases = ['shop_race'];

        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'race'])
            ->assertStatus(422)
            ->assertJsonPath('errors.name.0', 'Database with given name already exists.');

        $this->assertFalse(MysqlDatabase::query()->where('database', 'shop_race')->exists());
    }

    /** A database dropped outside the engine can be created again, so a backup can be restored into it. */
    public function test_a_recorded_database_the_server_lost_is_created_again_under_its_row(): void
    {
        $row = $this->shop->mysqlDatabases()->create(['database' => 'shop_wp']);

        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'wp'])
            ->assertSuccessful()
            ->assertJsonPath('data.database', 'shop_wp');

        $this->assertSame([['createDatabase', 'shop_wp']], $this->mysql->recorded());
        $this->assertSame([$row->id], MysqlDatabase::query()->where('database', 'shop_wp')->pluck('id')->all());
    }

    /** Recreating it adds no database, so a project at its limit gets it back too. */
    public function test_a_lost_database_is_created_again_at_the_databases_limit(): void
    {
        $this->shop->setMysqlDatabasesLimit(1);
        $this->shop->save();
        $this->shop->mysqlDatabases()->create(['database' => 'shop_wp']);

        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'shop_wp'])->assertSuccessful();

        $this->assertSame([['createDatabase', 'shop_wp']], $this->mysql->recorded());
        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'other'])
            ->assertUnprocessable()
            ->assertJsonPath('error_type', 'mysql_databases_limit_reached');
    }

    public function test_a_recorded_database_the_server_has_is_still_refused_as_taken(): void
    {
        $this->shop->mysqlDatabases()->create(['database' => 'shop_main']);
        $this->mysql->existingDatabases = ['shop_main'];

        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'main'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Database with given name already exists.');

        $this->assertSame(1, MysqlDatabase::query()->where('database', 'shop_main')->count());
    }

    public function test_a_deleted_database_is_dropped_and_revoked_from_every_user(): void
    {
        $this->shop->mysqlDatabases()->create(['database' => 'shop_main']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_two']);

        $this->deleteJson('/api/projects/shop/mysql/databases/main')
            ->assertOk()
            ->assertJsonPath('data.database', 'shop_main');

        $this->assertSame([
            ['deleteDatabase', 'shop_main'],
            ['revokeAllOnDatabase', 'shop_one', 'shop_main'],
            ['revokeAllOnDatabase', 'shop_two', 'shop_main'],
            ['revokeAllOnDatabase', 'sso_shop', 'shop_main'],
        ], $this->mysql->recorded());
        $this->assertFalse(MysqlDatabase::query()->where('database', 'shop_main')->exists());
    }

    public function test_users_are_listed_with_the_databases_they_are_granted(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);
        $this->mysql->grants = ['shop_one' => ['shop_main' => 'SELECT', 'shop_blog' => 'ALL PRIVILEGES']];

        $this->getJson('/api/projects/shop/mysql/users')
            ->assertOk()
            ->assertJsonPath('data.0.user', 'shop_one')
            ->assertJsonPath('data.0.databases', ['shop_main', 'shop_blog']);
    }

    public function test_a_user_is_created_with_the_project_prefix_and_recorded(): void
    {
        $this->postJson('/api/projects/shop/mysql/users', ['name' => 'writer', 'password' => 'long-enough-1'])
            ->assertCreated()
            ->assertJsonPath('data.user', 'shop_writer');

        $this->assertSame([['createUser', 'shop_writer', 'long-enough-1']], $this->mysql->recorded());
        $this->assertTrue(MysqlUser::query()->where('user', 'shop_writer')->exists());
    }

    public function test_a_deleted_user_is_dropped_and_forgotten(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);

        $this->deleteJson('/api/projects/shop/mysql/users/one')->assertOk()->assertJsonPath('data.user', 'shop_one');

        $this->assertSame([['deleteUser', 'shop_one']], $this->mysql->recorded());
        $this->assertFalse(MysqlUser::query()->where('user', 'shop_one')->exists());
    }

    public function test_a_renamed_user_keeps_its_row_under_the_new_name(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);

        $this->putJson('/api/projects/shop/mysql/users/one/rename', ['name' => 'two'])
            ->assertOk()
            ->assertJsonPath('data.user', 'shop_two');

        $this->assertSame([['renameUser', 'shop_one', 'shop_two']], $this->mysql->recorded());
        $this->assertSame(['shop_two'], MysqlUser::query()->pluck('user')->all());
    }

    public function test_a_rename_onto_the_users_own_name_is_a_no_op(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);

        $this->putJson('/api/projects/shop/mysql/users/shop_one/rename', ['name' => 'shop_one'])
            ->assertOk()
            ->assertJsonPath('data.user', 'shop_one');
        $this->putJson('/api/projects/shop/mysql/users/one/rename', ['name' => 'one'])
            ->assertOk()
            ->assertJsonPath('data.user', 'shop_one');

        $this->assertSame([], $this->mysql->recorded());
        $this->assertSame(['shop_one'], MysqlUser::query()->pluck('user')->all());
    }

    public function test_a_password_change_reaches_sites_db_and_leaves_other_users_stored_password_alone(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);

        $this->putJson('/api/projects/shop/mysql/users/one/change-password', ['password' => 'another-secret'])
            ->assertOk()
            ->assertJsonPath('data.user', 'shop_one');

        $this->assertSame(['changeUserPassword', 'shop_one', 'another-secret'], $this->mysql->recorded()[0] ?? null);
        $this->assertArrayNotHasKey(AppDatabase::PASSWORD_DETAIL, $this->shop->fresh()->getDetails());
    }

    /**
     * ALTER USER refuses the old password to new sign-ins only, so a password change ends the connections opened with
     * it.
     */
    public function test_a_password_change_ends_the_sessions_opened_with_the_old_one(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);

        $this->putJson('/api/projects/shop/mysql/users/one/change-password', ['password' => 'another-secret'])->assertOk();

        $this->assertSame([
            ['changeUserPassword', 'shop_one', 'another-secret'],
            ['killSessions', 'shop_one'],
        ], $this->mysql->recorded());
    }

    /** A password holding a NUL is refused: MySQL would store one no client could send back. */
    public function test_a_password_with_a_control_character_is_refused_on_create_and_on_change(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);
        $message = 'Password cannot contain a tab, a line break or another control character.';

        foreach (["abcd\0efgh", "abcd\tefgh", "abcd\nefgh"] as $password) {
            $this->postJson('/api/projects/shop/mysql/users', ['name' => 'writer', 'password' => $password])
                ->assertStatus(422)
                ->assertJsonPath('errors.password.0', $message);
            $this->putJson('/api/projects/shop/mysql/users/one/change-password', ['password' => $password])
                ->assertStatus(422)
                ->assertJsonPath('errors.password.0', $message);
        }

        $this->assertSame([], $this->mysql->recorded());
        $this->assertFalse(MysqlUser::query()->where('user', 'shop_writer')->exists());
    }

    public function test_a_password_change_of_the_app_user_is_kept_for_the_next_deploy(): void
    {
        $this->shop->mysqlUsers()->create(['user' => AppDatabase::nameFor($this->shop)]);

        $this->putJson('/api/projects/shop/mysql/users/'.AppDatabase::SUFFIX.'/change-password', ['password' => 'another-secret'])
            ->assertOk();

        $this->assertSame('another-secret', $this->shop->fresh()->getDetails()[AppDatabase::PASSWORD_DETAIL] ?? null);
    }

    public function test_a_grant_is_shown_updated_and_revoked(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_main']);
        $this->mysql->grants = ['shop_one' => ['shop_main' => 'SELECT, INSERT']];

        $this->getJson('/api/projects/shop/mysql/privileges/one/main')->assertOk()->assertExactJson(['data' => 'SELECT, INSERT']);
        $this->putJson('/api/projects/shop/mysql/privileges/one/main', ['privileges' => 'ALL PRIVILEGES'])
            ->assertOk()
            ->assertExactJson(['success' => true]);
        $this->deleteJson('/api/projects/shop/mysql/privileges/one/main')->assertOk()->assertExactJson(['success' => true]);

        $this->assertSame([
            ['updatePrivileges', 'shop_one', 'shop_main', 'ALL PRIVILEGES'],
            ['revokeAllOnDatabase', 'shop_one', 'shop_main'],
        ], $this->mysql->recorded());
    }

    public function test_the_grant_a_read_answers_is_accepted_back_whatever_its_spacing_and_case(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_main']);
        $this->mysql->grants = ['shop_one' => ['shop_main' => 'SELECT, INSERT']];

        $read = $this->getJson('/api/projects/shop/mysql/privileges/one/main')->json('data');
        $this->putJson('/api/projects/shop/mysql/privileges/one/main', ['privileges' => $read])->assertOk();
        $this->putJson('/api/projects/shop/mysql/privileges/one/main', ['privileges' => ' select ,lock  tables,'])->assertOk();

        $this->assertSame([
            ['updatePrivileges', 'shop_one', 'shop_main', 'SELECT,INSERT'],
            ['updatePrivileges', 'shop_one', 'shop_main', 'SELECT,LOCK TABLES'],
        ], $this->mysql->recorded());
    }

    public function test_a_database_the_user_has_no_grant_on_shows_an_empty_grant(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_main']);

        $this->getJson('/api/projects/shop/mysql/privileges/one/main')->assertOk()->assertExactJson(['data' => '']);
    }
}
