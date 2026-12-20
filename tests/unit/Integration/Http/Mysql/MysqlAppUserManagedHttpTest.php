<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A container project's application connects as the user its deploy made, with the password in its compose
 * environment. Renaming that user, changing its password or its grant on the application database cut the running
 * app off its database until the next deploy, and a rebuild made the user again beside the renamed one; all were
 * answered 200 while a delete of the user was refused.
 */
class MysqlAppUserManagedHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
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
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_', 'template' => 'dind']);
        $this->shop->setDetails([AppDatabase::PASSWORD_DETAIL => 'deployed-secret']);
        $this->shop->save();
        $this->shop->mysqlDatabases()->create(['database' => 'shop_app']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_extra']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_other']);
    }

    public function test_renaming_the_application_user_is_refused(): void
    {
        $this->putJson('/api/projects/shop/mysql/users/app/rename', ['name' => 'appx'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'user')
            ->assertJsonPath('problems.0.code', 'managed_database');

        $this->assertSame([], $this->mysql->recorded());
        $this->assertTrue(MysqlUser::query()->where('user', 'shop_app')->exists());
        $this->assertFalse(MysqlUser::query()->where('user', 'shop_appx')->exists());
    }

    public function test_changing_the_application_users_password_is_refused(): void
    {
        $this->putJson('/api/projects/shop/mysql/users/app/change-password', ['password' => 'another-secret'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'user')
            ->assertJsonPath('problems.0.code', 'managed_database');

        $this->assertSame([], $this->mysql->recorded());
        $this->assertSame('deployed-secret', $this->shop->fresh()->getDetails()[AppDatabase::PASSWORD_DETAIL] ?? null);
    }

    public function test_narrowing_or_revoking_the_application_users_grant_on_its_database_is_refused(): void
    {
        $this->putJson('/api/projects/shop/mysql/privileges/app/app', ['privileges' => 'SELECT'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'privileges')
            ->assertJsonPath('problems.0.code', 'managed_database');
        $this->deleteJson('/api/projects/shop/mysql/privileges/app/app')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'managed_database');

        $this->assertSame([], $this->mysql->recorded());
    }

    /** What the deploy gives it, and its grants on any other database, can still be set. */
    public function test_the_application_users_full_grant_and_its_grants_elsewhere_can_still_be_set(): void
    {
        $this->putJson('/api/projects/shop/mysql/privileges/app/app', ['privileges' => 'ALL PRIVILEGES'])->assertOk();
        $this->putJson('/api/projects/shop/mysql/privileges/app/extra', ['privileges' => 'SELECT'])->assertOk();
        $this->deleteJson('/api/projects/shop/mysql/privileges/app/extra')->assertOk();

        $this->assertSame([
            ['updatePrivileges', 'shop_app', 'shop_app', 'ALL PRIVILEGES'],
            ['updatePrivileges', 'shop_app', 'shop_extra', 'SELECT'],
            ['revokeAllOnDatabase', 'shop_app', 'shop_extra'],
        ], $this->mysql->recorded());
    }

    public function test_the_projects_other_users_are_renamed_given_passwords_and_grants_as_before(): void
    {
        $this->putJson('/api/projects/shop/mysql/privileges/other/app', ['privileges' => 'SELECT'])->assertOk();
        $this->putJson('/api/projects/shop/mysql/users/other/change-password', ['password' => 'another-secret'])->assertOk();
        $this->putJson('/api/projects/shop/mysql/users/other/rename', ['name' => 'renamed'])->assertOk();

        $this->assertContains(['updatePrivileges', 'shop_other', 'shop_app', 'SELECT'], $this->mysql->recorded());
        $this->assertContains(['changeUserPassword', 'shop_other', 'another-secret'], $this->mysql->recorded());
        $this->assertContains(['renameUser', 'shop_other', 'shop_renamed'], $this->mysql->recorded());
        $this->assertSame('deployed-secret', $this->shop->fresh()->getDetails()[AppDatabase::PASSWORD_DETAIL] ?? null);
    }
}
