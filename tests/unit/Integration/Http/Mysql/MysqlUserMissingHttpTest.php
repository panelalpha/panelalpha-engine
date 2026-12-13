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
use Tests\Support\RefusingPdoStatement;
use Tests\TestCase;

/** A project's MySQL user whose account sites-db no longer has: delete lets the record go, every other change is refused. */
class MysqlUserMissingHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PASSWORD = 'test-secret-value';

    private const MISSING = "MySQL user 'shop_app' no longer exists on the database server; delete it and create it again.";

    private User $shop;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_db']);
        $this->serverWithoutTheAccount();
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

    public function test_deleting_a_user_the_server_no_longer_has_removes_the_record(): void
    {
        $this->deleteJson('/api/projects/shop/mysql/users/app')->assertOk()->assertJsonPath('data.user', 'shop_app');

        $this->assertFalse(MysqlUser::query()->where('user', 'shop_app')->exists());
    }

    public function test_granting_privileges_to_a_user_the_server_no_longer_has_is_refused_as_missing(): void
    {
        $response = $this->putJson('/api/projects/shop/mysql/privileges/app/db', ['privileges' => 'SELECT']);

        $this->assertMissing($response);
        $this->assertNoStatementStartingWith('GRANT');
    }

    public function test_renaming_a_user_the_server_no_longer_has_is_refused_as_missing_and_keeps_the_old_name(): void
    {
        $response = $this->putJson('/api/projects/shop/mysql/users/app/rename', ['name' => 'web']);

        $this->assertMissing($response);
        $this->assertSame(['shop_app'], MysqlUser::query()->pluck('user')->all());
        $this->assertNoStatementStartingWith('RENAME USER');
    }

    public function test_a_password_change_for_a_user_the_server_no_longer_has_is_refused_as_missing_and_never_recreates_it(): void
    {
        $response = $this->putJson('/api/projects/shop/mysql/users/app/change-password', ['password' => self::PASSWORD]);

        $this->assertMissing($response);
        $this->assertStringNotContainsString(self::PASSWORD, (string) $response->getContent());
        $this->assertNoStatementStartingWith('ALTER USER');
        $this->assertNoStatementStartingWith('CREATE USER');
    }

    public function test_reading_and_revoking_privileges_of_a_user_the_server_no_longer_has_find_none(): void
    {
        $this->getJson('/api/projects/shop/mysql/privileges/app/db')->assertOk()->assertJsonPath('data', '');
        $this->deleteJson('/api/projects/shop/mysql/privileges/app/db')->assertOk()->assertJsonPath('success', true);

        $this->assertNoStatementStartingWith('REVOKE');
    }

    private function assertMissing(TestResponse $response): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('message', self::MISSING)
            ->assertJsonPath('errors.dbuser.0', self::MISSING)
            ->assertJsonPath('problems.0.field', 'dbuser')
            ->assertJsonPath('problems.0.code', 'mysql_user_missing')
            ->assertJsonPath('problems.0.message', self::MISSING);
    }

    private function assertNoStatementStartingWith(string $prefix): void
    {
        foreach ($this->sent as $statement) {
            $this->assertStringStartsNotWith($prefix, $statement);
        }
    }

    /** sites-db as MariaDB answers once `shop_app` is gone: mysql.user is empty and every account statement naming it fails. */
    private function serverWithoutTheAccount(): void
    {
        $sent = &$this->sent;
        $server = new class($sent) extends PDO
        {
            private const REFUSALS = [
                'DROP USER IF EXISTS' => null,
                'DROP USER' => "SQLSTATE[HY000]: General error: 1396 Operation DROP USER failed for 'shop_app'@'%'",
                'RENAME USER' => "SQLSTATE[HY000]: General error: 1396 Operation RENAME USER failed for 'shop_app'@'%'",
                'ALTER USER' => "SQLSTATE[HY000]: General error: 1396 Operation ALTER USER failed for 'shop_app'@'%'",
                'SHOW GRANTS' => "SQLSTATE[42000]: Syntax error or access violation: 1141 There is no such grant defined for user 'shop_app' on host '%'",
                'GRANT' => "SQLSTATE[28000]: Invalid authorization specification: 1133 Can't find any matching row in the user table",
                'REVOKE' => "SQLSTATE[42000]: Syntax error or access violation: 1141 There is no such grant defined for user 'shop_app' on host '%'",
            ];

            /** @param  list<string>  $sent */
            public function __construct(private array &$sent)
            {
                parent::__construct('sqlite::memory:');
                $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                parent::exec("ATTACH DATABASE ':memory:' AS mysql");
                parent::exec('CREATE TABLE mysql.user (user TEXT)');
                $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RefusingPdoStatement::class]);
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT')) {
                    return parent::prepare($query, $options);
                }
                $this->sent[] = $query;
                $statement = parent::prepare('SELECT '.implode(', ', array_fill(0, max(1, substr_count($query, '?')), '?')));
                if ($statement instanceof RefusingPdoStatement) {
                    $statement->refusal = self::refusalOf($query);
                }

                return $statement;
            }

            public function exec(string $statement): int|false
            {
                $this->sent[] = $statement;
                $refusal = self::refusalOf($statement);
                if ($refusal !== null) {
                    throw new \PDOException($refusal);
                }

                return 0;
            }

            private static function refusalOf(string $statement): ?string
            {
                foreach (self::REFUSALS as $prefix => $reason) {
                    if (str_starts_with($statement, $prefix)) {
                        return $reason;
                    }
                }

                return null;
            }
        };
        $mysql = new class($server) extends Mysql
        {
            public function __construct(private readonly PDO $server)
            {
                parent::__construct();
            }

            public function users(): Users
            {
                return new Users($this->server, '%');
            }

            public function privileges(): Privileges
            {
                return new Privileges($this->server, '%');
            }
        };

        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly Mysql $sitesDb) {}

            public function mysql(): Mysql
            {
                return $this->sitesDb;
            }
        });
    }
}
