<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Services\Mysql;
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
    }

    public function test_a_password_change_for_a_user_the_server_no_longer_has_is_refused_with_its_reason(): void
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
        $this->serverRefusing("SQLSTATE[HY000]: General error: 1396 Operation DROP USER failed for 'shop_app'@'%'");

        $response = $this->deleteJson('/api/projects/shop/mysql/users/app');

        $this->assertRefused($response, "Deleting MySQL user 'shop_app' failed: SQLSTATE[HY000]: General error: 1396 Operation DROP USER failed for 'shop_app'@'%'");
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

    /** sites-db, answering every account statement with $reason. */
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
                throw new \PDOException($this->reason);
            }
        };
        $users = new Users($refusing, '%');

        $this->app->instance(System::class, new class($users) extends System
        {
            public function __construct(private readonly Users $users) {}

            public function mysql(): Mysql
            {
                return new class($this->users) extends Mysql
                {
                    public function __construct(private readonly Users $refusing)
                    {
                        parent::__construct();
                    }

                    public function users(): Users
                    {
                        return $this->refusing;
                    }
                };
            }
        });
    }
}
