<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Mysql\Users;
use Illuminate\Testing\TestResponse;
use PDO;
use PDOStatement;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A statement sites-db refuses on a project's MySQL user answers 422 with the server's reason, never the password. */
class MysqlUserRefusedHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PASSWORD = 'test-secret-value';

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        // These projects run no WordPress: a delete reads no wp-config.php (MysqlSiteDatabaseUserDeleteHttpTest covers one that does).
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

    public function test_a_password_change_the_server_refuses_is_refused_with_its_reason(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->serverRefusing("SQLSTATE[HY000]: General error: 1396 Operation ALTER USER failed for 'shop_app'@'%'");

        $response = $this->putJson('/api/projects/shop/mysql/users/app/change-password', ['password' => self::PASSWORD]);

        $this->assertRefused($response, "Changing the password of MySQL user 'shop_app' failed: SQLSTATE[HY000]: General error: 1396 Operation ALTER USER failed for 'shop_app'@'%'");
    }

    public function test_a_refusal_quoting_the_statement_answers_without_the_password(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->serverRefusing("SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use near '".self::PASSWORD."' at line 1");

        $response = $this->putJson('/api/projects/shop/mysql/users/app/change-password', ['password' => self::PASSWORD]);

        $this->assertRefused($response, "Changing the password of MySQL user 'shop_app' failed: SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use");
    }

    public function test_a_create_the_server_refuses_is_refused_with_its_reason_and_keeps_no_record(): void
    {
        $this->serverRefusing("SQLSTATE[HY000]: General error: 1396 Operation CREATE USER failed for 'shop_app'@'%'");

        $response = $this->postJson('/api/projects/shop/mysql/users', ['name' => 'app', 'password' => self::PASSWORD]);

        $this->assertRefused($response, "Creating MySQL user 'shop_app' failed: SQLSTATE[HY000]: General error: 1396 Operation CREATE USER failed for 'shop_app'@'%'");
        $this->assertFalse(MysqlUser::query()->where('user', 'shop_app')->exists());
    }

    public function test_a_delete_the_server_refuses_is_refused_with_its_reason_and_keeps_the_record(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->serverRefusing('SQLSTATE[42000]: Syntax error or access violation: 1227 Access denied; you need (at least one of) the CREATE USER privilege(s) for this operation');

        $response = $this->deleteJson('/api/projects/shop/mysql/users/app');

        $this->assertRefused($response, "Deleting MySQL user 'shop_app' failed: SQLSTATE[42000]: Syntax error or access violation: 1227 Access denied; you need (at least one of) the CREATE USER privilege(s) for this operation");
        $this->assertTrue(MysqlUser::query()->where('user', 'shop_app')->exists());
    }

    public function test_a_rename_the_server_refuses_is_refused_with_its_reason_and_keeps_the_old_name(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->serverRefusing("SQLSTATE[HY000]: General error: 1396 Operation RENAME USER failed for 'shop_app'@'%'");

        $response = $this->putJson('/api/projects/shop/mysql/users/app/rename', ['name' => 'web']);

        $this->assertRefused($response, "Renaming MySQL user 'shop_app' to 'shop_web' failed: SQLSTATE[HY000]: General error: 1396 Operation RENAME USER failed for 'shop_app'@'%'");
        $this->assertSame(['shop_app'], MysqlUser::query()->pluck('user')->all());
    }

    public function test_a_privilege_change_the_server_refuses_is_refused_with_its_reason(): void
    {
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_db']);
        $this->serverRefusing("SQLSTATE[42000]: Syntax error or access violation: 1044 Access denied for user 'root'@'%' to database 'shop_db'");

        $response = $this->putJson('/api/projects/shop/mysql/privileges/app/db', ['privileges' => 'SELECT']);

        $this->assertRefused($response, "Reading the privileges of MySQL user 'shop_app' failed: SQLSTATE[42000]: Syntax error or access violation: 1044 Access denied for user 'root'@'%' to database 'shop_db'");
    }

    private function assertRefused(TestResponse $response, string $reason): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('message', $reason)
            ->assertJsonPath('errors.dbuser.0', $reason)
            ->assertJsonPath('problems.0.field', 'dbuser')
            ->assertJsonPath('problems.0.code', 'mysql_user_refused')
            ->assertJsonPath('problems.0.message', $reason);
        $this->assertStringNotContainsString(self::PASSWORD, (string) $response->getContent());
    }

    /** sites-db, which still has every account and answers every statement on one with $reason. */
    private function serverRefusing(string $reason): void
    {
        $refusing = new class($reason) extends PDO
        {
            public function __construct(private readonly string $reason)
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT 1 FROM mysql.user')) {
                    return parent::prepare('SELECT ?', $options);
                }
                throw new \PDOException($this->reason);
            }
        };

        $this->app->instance(System::class, new class($refusing) extends System
        {
            public function __construct(private readonly PDO $refusing) {}

            public function mysql(): Mysql
            {
                return new class($this->refusing) extends Mysql
                {
                    public function __construct(private readonly PDO $refusing)
                    {
                        parent::__construct();
                    }

                    public function users(): Users
                    {
                        return new Users($this->refusing, '%');
                    }

                    public function privileges(): Privileges
                    {
                        return new Privileges($this->refusing, '%');
                    }
                };
            }
        });
    }
}
