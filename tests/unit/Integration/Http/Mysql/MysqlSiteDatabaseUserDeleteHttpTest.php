<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * DELETE /projects/{username}/mysql/users/{dbuser} refuses the user the site connects as, as the database delete
 * refuses the database it runs on, so wp-config.php never names a user that is gone.
 */
class MysqlSiteDatabaseUserDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    private ?string $wordPressUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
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
        $this->app->instance(SiteDatabase::class, new class($this) extends SiteDatabase
        {
            public function __construct(private readonly MysqlSiteDatabaseUserDeleteHttpTest $test) {}

            public function nameOf(User $user): ?string
            {
                return null;
            }

            public function userOf(User $user): ?string
            {
                return $this->test->wordPressUser();
            }
        });
    }

    public function wordPressUser(): ?string
    {
        return $this->wordPressUser;
    }

    public function test_the_user_wordpress_connects_as_is_refused_and_kept(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_wpmpjraf']);
        $this->wordPressUser = 'shop_wpmpjraf';

        $this->deleteJson('/api/projects/shop/mysql/users/shop_wpmpjraf')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'user')
            ->assertJsonPath('problems.0.code', 'managed_database');

        $this->assertSame([], $this->mysql->recorded());
        $this->assertTrue(MysqlUser::query()->where('user', 'shop_wpmpjraf')->exists());
    }

    public function test_another_user_of_a_wordpress_project_is_deleted(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_wpmpjraf']);
        $shop->mysqlUsers()->create(['user' => 'shop_spare']);
        $this->wordPressUser = 'shop_wpmpjraf';

        $this->deleteJson('/api/projects/shop/mysql/users/spare')
            ->assertOk()
            ->assertJsonPath('data.user', 'shop_spare');

        $this->assertSame([['deleteUser', 'shop_spare']], $this->mysql->recorded());
    }

    public function test_a_user_of_a_project_without_a_readable_wordpress_is_deleted(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_main']);

        $this->deleteJson('/api/projects/shop/mysql/users/main')->assertOk();

        $this->assertSame([['deleteUser', 'shop_main']], $this->mysql->recorded());
    }

    public function test_the_dind_application_user_is_refused(): void
    {
        $user = User::make([
            'username' => 'shop',
            'domain' => 'shop.example.test',
            'details' => ['mysql_prefix' => 'shop_', 'template' => 'dind'],
        ]);
        $user->save();
        $user->mysqlUsers()->create(['user' => 'shop_app']);
        $user->mysqlUsers()->create(['user' => 'shop_extra']);

        $this->deleteJson('/api/projects/shop/mysql/users/app')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'user')
            ->assertJsonPath('problems.0.code', 'managed_database');
        $this->assertSame([], $this->mysql->recorded());

        $this->deleteJson('/api/projects/shop/mysql/users/extra')->assertOk();
        $this->assertSame([['deleteUser', 'shop_extra']], $this->mysql->recorded());
    }
}
