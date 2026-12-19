<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Mysql\Users;
use PDO;
use PDOStatement;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `privileges: "ALL PRIVILEGES, SELECT"` is a GRANT MySQL refuses; the user's grant is kept rather than
 * revoked first and left empty.
 */
class MysqlPrivilegesKeptOnRefusalHttpTest extends TestCase
{
    use InMemoryDatabase;

    private User $shop;

    /** @var \ArrayObject<int, string> every statement sites-db was sent */
    private \ArrayObject $statements;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_app']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_db']);
    }

    public function test_all_privileges_listed_with_another_privilege_is_granted_as_all_privileges(): void
    {
        $this->server(refusing: 'ALL PRIVILEGES,');

        $this->putJson('/api/projects/shop/mysql/privileges/app/db', ['privileges' => 'ALL PRIVILEGES, SELECT'])
            ->assertOk();

        $this->assertSame(['GRANT ALL PRIVILEGES ON `shop\_db`.*'], $this->grants());
    }

    public function test_a_grant_the_server_refuses_puts_the_previous_privileges_back(): void
    {
        $this->server(refusing: 'GRANT SELECT,INSERT ');

        $this->putJson('/api/projects/shop/mysql/privileges/app/db', ['privileges' => 'SELECT, INSERT'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'mysql_user_refused');

        $this->assertSame(
            ['GRANT SELECT,INSERT ON `shop\_db`.*', 'GRANT ALL PRIVILEGES ON `shop\_db`.*'],
            $this->grants(),
            'the user was left without its previous grant',
        );
    }

    /** @return list<string> each GRANT sent, up to its target */
    private function grants(): array
    {
        $grants = array_values(array_filter($this->statements->getArrayCopy(), static fn (string $s): bool => str_starts_with($s, 'GRANT ')));

        return array_map(static fn (string $s): string => (string) strstr($s, ' TO ', true), $grants);
    }

    /** sites-db with shop_app holding ALL PRIVILEGES on shop_db, refusing any GRANT whose text contains $refusing. */
    private function server(string $refusing): void
    {
        $this->statements = new \ArrayObject;
        $pdo = new class($refusing, $this->statements) extends PDO
        {
            /** @param \ArrayObject<int, string> $statements */
            public function __construct(private readonly string $refusing, private readonly \ArrayObject $statements)
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->statements[] = $query;
                if (str_starts_with($query, 'SELECT 1 FROM mysql.user')) {
                    return parent::prepare('SELECT ?', $options);
                }
                if (str_starts_with($query, 'SHOW GRANTS')) {
                    return parent::prepare("SELECT 'GRANT ALL PRIVILEGES ON `shop_db`.* TO `shop_app`@`%`'", $options);
                }
                if (str_starts_with($query, 'GRANT ') && str_contains($query, $this->refusing)) {
                    throw new \PDOException('SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax');
                }

                return parent::prepare('SELECT 1', $options);
            }

            public function exec(string $statement): int|false
            {
                $this->statements[] = $statement;

                return 0;
            }
        };

        $this->app->instance(System::class, new class($pdo) extends System
        {
            public function __construct(private readonly PDO $pdo) {}

            public function mysql(): Mysql
            {
                return new class($this->pdo) extends Mysql
                {
                    public function __construct(private readonly PDO $pdo)
                    {
                        parent::__construct();
                    }

                    public function users(): Users
                    {
                        return new Users($this->pdo, '%');
                    }

                    public function privileges(): Privileges
                    {
                        return new Privileges($this->pdo, '%');
                    }
                };
            }
        });
    }
}
