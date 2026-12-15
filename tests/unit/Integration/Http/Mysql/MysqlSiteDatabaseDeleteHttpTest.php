<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * DELETE /projects/{username}/mysql/databases/{dbname} refuses the database the project's site runs on, as a rename
 * refuses the deploy's application database.
 */
class MysqlSiteDatabaseDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    private ?string $wordPressDatabase = null;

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
            public function __construct(private readonly MysqlSiteDatabaseDeleteHttpTest $test) {}

            public function nameOf(User $user): ?string
            {
                return $this->test->wordPressDatabase();
            }
        });
    }

    public function wordPressDatabase(): ?string
    {
        return $this->wordPressDatabase;
    }

    public function test_the_database_wordpress_runs_on_is_refused_and_kept(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlDatabases()->create(['database' => 'shop_wpwmz922']);
        $this->wordPressDatabase = 'shop_wpwmz922';

        $this->deleteJson('/api/projects/shop/mysql/databases/shop_wpwmz922', ['confirm' => true])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'database')
            ->assertJsonPath('problems.0.code', 'managed_database');

        $this->assertSame([], $this->mysql->recorded());
        $this->assertTrue(MysqlDatabase::query()->where('database', 'shop_wpwmz922')->exists());
    }

    public function test_another_database_of_a_wordpress_project_is_deleted(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlDatabases()->create(['database' => 'shop_wpwmz922']);
        $shop->mysqlDatabases()->create(['database' => 'shop_spare']);
        $this->wordPressDatabase = 'shop_wpwmz922';

        $this->deleteJson('/api/projects/shop/mysql/databases/spare')
            ->assertOk()
            ->assertJsonPath('data.database', 'shop_spare');

        $this->assertSame([['deleteDatabase', 'shop_spare'], ['revokeAllOnDatabase', 'sso_shop', 'shop_spare']], $this->mysql->recorded());
    }

    public function test_a_database_of_a_project_without_a_readable_wordpress_is_deleted(): void
    {
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlDatabases()->create(['database' => 'shop_main']);

        $this->deleteJson('/api/projects/shop/mysql/databases/main')->assertOk();

        $this->assertSame([['deleteDatabase', 'shop_main'], ['revokeAllOnDatabase', 'sso_shop', 'shop_main']], $this->mysql->recorded());
    }

    public function test_the_dind_application_database_is_refused(): void
    {
        $user = User::make([
            'username' => 'shop',
            'domain' => 'shop.example.test',
            'details' => ['mysql_prefix' => 'shop_', 'template' => 'dind'],
        ]);
        $user->save();
        $user->mysqlDatabases()->create(['database' => 'shop_app']);
        $user->mysqlDatabases()->create(['database' => 'shop_extra']);

        $this->deleteJson('/api/projects/shop/mysql/databases/app')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'managed_database');
        $this->assertSame([], $this->mysql->recorded());

        $this->deleteJson('/api/projects/shop/mysql/databases/extra')->assertOk();
        $this->assertSame([['deleteDatabase', 'shop_extra'], ['revokeAllOnDatabase', 'sso_shop', 'shop_extra']], $this->mysql->recorded());
    }

    public function test_container_and_plain_php_projects_are_not_asked_for_a_wordpress(): void
    {
        $dind = User::make(['username' => 'box', 'domain' => 'box.example.test', 'details' => ['mysql_prefix' => 'box_', 'template' => 'dind']]);
        $dind->save();
        $php = $this->makeUser('plain', ['mysql_prefix' => 'plain_']);
        $php->setAttribute('app_type', 'php');
        $php->save();

        $this->assertNull((new SiteDatabase)->nameOf($dind));
        $this->assertNull((new SiteDatabase)->nameOf($php));
    }
}
