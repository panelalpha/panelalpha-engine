<?php

namespace Tests\Integration\System;

use App\Exceptions\MysqlUserMissingException;
use App\Exceptions\MysqlUserRefusedException;
use App\System\Services\Mysql\Privileges;
use PDO;
use PDOStatement;
use Tests\TestCase;

/** Every privilege statement sites-db refuses becomes a refusal naming the server's reason, never a bare PDO failure. */
class MysqlPrivilegesRefusalTest extends TestCase
{
    public const REASON = "SQLSTATE[42000]: Syntax error or access violation: 1044 Access denied for user 'root'@'%' to database 'alice_db'";

    public function test_a_grant_the_server_refuses_is_refused_with_its_reason(): void
    {
        $privileges = $this->privileges(['alice_u'], ['GRANT USAGE ON *.* TO `alice_u`@`%`'], 'GRANT');

        $this->assertRefused(
            fn () => $privileges->updatePrivileges('alice_u', 'alice_db', 'SELECT'),
            "Granting SELECT on 'alice_db' to MySQL user 'alice_u' failed: ".self::REASON,
        );
    }

    public function test_a_revoke_on_one_database_the_server_refuses_is_refused_with_its_reason(): void
    {
        $privileges = $this->privileges(['alice_u'], ['GRANT SELECT ON `alice_db`.* TO `alice_u`@`%`'], 'REVOKE');

        $this->assertRefused(
            fn () => $privileges->revokeIfExists('alice_u', 'alice_db'),
            "Revoking the privileges of MySQL user 'alice_u' on 'alice_db' failed: ".self::REASON,
        );
    }

    public function test_revoking_every_privilege_the_server_refuses_is_refused_with_its_reason(): void
    {
        $privileges = $this->privileges(['alice_u'], [], 'REVOKE');

        $this->assertRefused(
            fn () => $privileges->revokeAll('alice_u'),
            "Revoking every privilege of MySQL user 'alice_u' failed: ".self::REASON,
        );
    }

    public function test_a_flush_the_server_refuses_is_refused_with_its_reason(): void
    {
        $privileges = $this->privileges(['alice_u'], [], 'FLUSH');

        $this->assertRefused(
            fn () => $privileges->updatePrivileges('alice_u', 'alice_db', 'SELECT'),
            "Granting SELECT on 'alice_db' to MySQL user 'alice_u' failed: ".self::REASON,
        );
    }

    public function test_a_grant_to_a_user_the_server_no_longer_has_is_refused_as_missing_before_anything_is_sent(): void
    {
        $sent = [];
        $privileges = $this->privileges([], [], 'GRANT', $sent);

        try {
            $privileges->updatePrivileges('alice_u', 'alice_db', 'SELECT');
            $this->fail('the grant should have been refused');
        } catch (MysqlUserMissingException $e) {
            $this->assertSame("MySQL user 'alice_u' no longer exists on the database server; delete it and create it again.", $e->getMessage());
            $this->assertSame('mysql_user_missing', $e->asProblem()->problems[0]['code']);
        }
        $this->assertSame([], $sent);
    }

    private function assertRefused(callable $statement, string $reason): void
    {
        try {
            $statement();
            $this->fail('the statement should have been refused');
        } catch (MysqlUserRefusedException $e) {
            $this->assertNotInstanceOf(MysqlUserMissingException::class, $e);
            $this->assertSame($reason, $e->getMessage());
            $this->assertSame('mysql_user_refused', $e->asProblem()->problems[0]['code']);
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * A Privileges on a server holding $accounts, whose `SHOW GRANTS` answers with $grantLines and which refuses every
     * statement starting with $refused; every statement but the lookups is recorded in $sent.
     *
     * @param  list<string>  $accounts
     * @param  list<string>  $grantLines
     * @param  list<string>  $sent
     */
    private function privileges(array $accounts, array $grantLines, string $refused, array &$sent = []): Privileges
    {
        $pdo = new class($accounts, $grantLines, $refused, $sent) extends PDO
        {
            /**
             * @param  list<string>  $accounts
             * @param  list<string>  $grantLines
             * @param  list<string>  $sent
             */
            public function __construct(private array $accounts, private array $grantLines, private string $refused, private array &$sent)
            {
                parent::__construct('sqlite::memory:');
                $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT 1 FROM mysql.user')) {
                    return parent::prepare($this->accounts === [] ? 'SELECT ? WHERE 0' : 'SELECT ?');
                }
                if (str_starts_with($query, 'SHOW GRANTS')) {
                    $rows = array_map(fn (string $line): string => 'SELECT '.$this->quote($line), $this->grantLines);

                    return parent::prepare($rows === [] ? 'SELECT 1 WHERE 0' : implode(' UNION ALL ', $rows));
                }
                $this->refuseOrRecord($query);

                return parent::prepare('SELECT 1');
            }

            public function exec(string $statement): int|false
            {
                $this->refuseOrRecord($statement);

                return 0;
            }

            private function refuseOrRecord(string $statement): void
            {
                $this->sent[] = $statement;
                if (str_starts_with($statement, $this->refused)) {
                    throw new \PDOException(MysqlPrivilegesRefusalTest::REASON);
                }
            }
        };

        return new Privileges($pdo, '%');
    }
}
