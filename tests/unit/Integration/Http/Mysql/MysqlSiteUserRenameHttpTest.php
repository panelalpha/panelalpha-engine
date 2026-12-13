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
 * Renaming the MySQL user the project's WordPress names in wp-config.php is refused, as it would take the site down.
 */
class MysqlSiteUserRenameHttpTest extends TestCase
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
            public function __construct(private readonly MysqlSiteUserRenameHttpTest $test) {}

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

    public function test_the_user_wordpress_connects_as_is_not_renamed(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_wpu1']);
        $this->wordPressUser = 'shop_wpu1';

        $this->putJson('/api/projects/shop/mysql/users/wpu1/rename', ['name' => 'siteu2'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertSame([], $this->mysql->recorded());
        $this->assertSame(['shop_wpu1'], MysqlUser::query()->pluck('user')->all());
    }

    public function test_another_user_of_a_wordpress_project_is_renamed(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_wpu1']);
        $shop->mysqlUsers()->create(['user' => 'shop_extra']);
        $this->wordPressUser = 'shop_wpu1';

        $this->putJson('/api/projects/shop/mysql/users/extra/rename', ['name' => 'other'])->assertOk();

        $this->assertSame([['renameUser', 'shop_extra', 'shop_other']], $this->mysql->recorded());
    }
}
