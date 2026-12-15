<?php

namespace Tests\Integration\System;

use App\Exceptions\MysqlUserMissingException;
use App\Exceptions\MysqlUserRefusedException;
use App\System\Services\Mysql\Users;
use PDO;
use PDOStatement;
use Tests\TestCase;

/**
 * The account statements a project's MySQL users are managed with, bound to the host the engine grants on.
 */
class MysqlUsersStatementsTest extends TestCase
{
    public function test_a_user_exists_when_mysql_user_holds_its_name(): void
    {
        $users = new Users($this->server(['alice_u', 'bob_u']), '%');

        $this->assertTrue($users->userExists('alice_u'));
        $this->assertFalse($users->userExists('carol_u'));
    }

    /** Every project user shares sites-db's connections with the others: one site holding them all locked the rest out. */
    public function test_a_user_is_created_on_the_host_with_its_password_bound_and_its_connections_capped(): void
    {
        $pdo = $this->server();

        (new Users($pdo, '%'))->createUser('alice_u', 's3cret');

        $this->assertSame([["CREATE USER ?@'%' IDENTIFIED BY ? WITH MAX_USER_CONNECTIONS 50", 'alice_u', 's3cret']], $this->statements($pdo));
    }

    public function test_a_user_made_from_a_password_hash_has_its_connections_capped(): void
    {
        $pdo = $this->server();

        (new Users($pdo, '%'))->createUserFromNativeHash('alice_u', '*0123456789ABCDEF0123456789ABCDEF01234567');

        $this->assertSame([
            ["CREATE USER ?@'%' IDENTIFIED VIA mysql_native_password USING ? WITH MAX_USER_CONNECTIONS 50", 'alice_u', '*0123456789ABCDEF0123456789ABCDEF01234567'],
        ], $this->statements($pdo));
    }

    /** Users made before the cap get it on update; a limit set on a user by hand stays, and root is the engine's. */
    public function test_only_the_users_on_the_host_with_unlimited_connections_are_capped(): void
    {
        $pdo = $this->server();
        $insert = $pdo->prepare('INSERT INTO mysql.user (user, host, max_user_connections) VALUES (?, ?, ?)');
        foreach ([['alice_u', '%', 0], ['bob_u', '%', 0], ['carol_u', '%', 10], ['root', '%', 0], ['dave_u', 'localhost', 0]] as $row) {
            $insert->execute($row);
        }

        $capped = (new Users($pdo, '%'))->capUncapped();

        $this->assertSame(['alice_u', 'bob_u'], $capped);
        $this->assertSame([
            ["ALTER USER ?@'%' WITH MAX_USER_CONNECTIONS 50", 'alice_u', null],
            ["ALTER USER ?@'%' WITH MAX_USER_CONNECTIONS 50", 'bob_u', null],
        ], $this->statements($pdo));
    }

    /** DROP USER refused only new sign-ins: a session the user had open kept reading the database after the delete. */
    public function test_a_user_is_dropped_on_the_host_and_its_open_sessions_are_ended_after(): void
    {
        $pdo = $this->server();

        (new Users($pdo, 'localhost'))->deleteUser('alice_u');

        $this->assertSame([
            ["DROP USER IF EXISTS ?@'localhost'", 'alice_u', null],
            ["KILL CONNECTION USER 'alice_u'@'localhost'", null, null],
        ], $this->statements($pdo));
    }

    public function test_a_kill_the_server_refuses_does_not_fail_the_delete(): void
    {
        $pdo = $this->server(refuseKill: true);

        (new Users($pdo, '%'))->deleteUser('alice_u');

        $this->assertSame([["DROP USER IF EXISTS ?@'%'", 'alice_u', null]], $this->statements($pdo));
    }

    public function test_a_user_is_renamed_on_the_same_host(): void
    {
        $pdo = $this->server(['alice_u']);

        (new Users($pdo, '%'))->renameUser('alice_u', 'bob_u');

        $this->assertSame([["RENAME USER ?@'%' TO ?@'%'", 'alice_u', 'bob_u']], $this->statements($pdo));
    }

    public function test_a_password_change_is_flushed(): void
    {
        $pdo = $this->server(['alice_u']);

        (new Users($pdo, '%'))->changeUserPassword('alice_u', 'n3w');

        $this->assertSame([
            ["ALTER USER ?@'%' IDENTIFIED BY ?", 'alice_u', 'n3w'],
            ['FLUSH PRIVILEGES', null, null],
        ], $this->statements($pdo));
    }

    /** A suspended project's users kept signing in to the database server, which the web server and the API never see. */
    public function test_a_user_is_locked_and_unlocked_on_the_host_and_one_the_server_lost_is_no_failure(): void
    {
        $pdo = $this->server();
        $users = new Users($pdo, '%');

        $users->setLocked('alice_u', true);
        $users->setLocked('alice_u', false);

        $this->assertSame([
            ["ALTER USER IF EXISTS ?@'%' ACCOUNT LOCK", 'alice_u', null],
            ["ALTER USER IF EXISTS ?@'%' ACCOUNT UNLOCK", 'alice_u', null],
        ], $this->statements($pdo));
    }

    public function test_a_user_the_server_no_longer_has_is_neither_renamed_nor_given_a_password(): void
    {
        $pdo = $this->server();
        $users = new Users($pdo, '%');

        foreach ([fn () => $users->renameUser('alice_u', 'bob_u'), fn () => $users->changeUserPassword('alice_u', 'test-secret-value')] as $statement) {
            try {
                $statement();
                $this->fail('the statement should have been refused');
            } catch (MysqlUserMissingException $e) {
                $this->assertSame("MySQL user 'alice_u' no longer exists on the database server; delete it and create it again.", $e->getMessage());
            }
        }
        $this->assertSame([], $this->statements($pdo));
    }

    public function test_a_lookup_the_server_refuses_is_refused_with_its_reason(): void
    {
        $refusing = new class extends PDO
        {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                throw new \PDOException("SQLSTATE[42000]: Syntax error or access violation: 1142 SELECT command denied to user 'root'@'%' for table `mysql`.`user`");
            }
        };

        try {
            (new Users($refusing, '%'))->changeUserPassword('alice_u', 'test-secret-value');
            $this->fail('the lookup should have been refused');
        } catch (MysqlUserRefusedException $e) {
            $this->assertSame("Looking up MySQL user 'alice_u' failed: SQLSTATE[42000]: Syntax error or access violation: 1142 SELECT command denied to user 'root'@'%' for table `mysql`.`user`", $e->getMessage());
        }
    }

    public function test_a_refused_create_or_password_change_never_repeats_the_password(): void
    {
        $refusing = new class extends PDO
        {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
                $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                return parent::prepare(str_starts_with($query, 'SELECT 1 FROM mysql.user') ? 'SELECT ?' : $query, $options);
            }
        };
        $users = new Users($refusing, '%');

        foreach ([fn () => $users->createUser('alice_u', 'Pl41n-s3cret'), fn () => $users->changeUserPassword('alice_u', 'Pl41n-s3cret')] as $statement) {
            try {
                $statement();
                $this->fail('the statement should have been refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString("MySQL user 'alice_u'", $e->getMessage());
                $this->assertStringNotContainsString('Pl41n-s3cret', $e->getMessage());
                $this->assertNull($e->getPrevious());
            }
        }
    }

    public function test_a_refusal_whose_server_reason_quotes_the_statement_never_repeats_the_password(): void
    {
        $quoting = new class extends PDO
        {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT 1 FROM mysql.user')) {
                    return parent::prepare('SELECT ?', $options);
                }
                throw new \PDOException("SQLSTATE[42000]: Syntax error or access violation: 1064 You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use near 'test-secret-value' at line 1");
            }
        };
        $users = new Users($quoting, '%');

        foreach ([fn () => $users->createUser('alice_u', 'test-secret-value'), fn () => $users->changeUserPassword('alice_u', 'test-secret-value')] as $statement) {
            try {
                $statement();
                $this->fail('the statement should have been refused');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString("MySQL user 'alice_u' failed: SQLSTATE[42000]", $e->getMessage());
                $this->assertStringContainsString('1064', $e->getMessage());
                $this->assertStringNotContainsString('test-secret-value', $e->getMessage());
            }
        }
    }

    public function test_a_server_reason_repeating_the_password_has_it_masked(): void
    {
        $repeating = new class extends PDO
        {
            public function __construct()
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                throw new \PDOException("SQLSTATE[HY000]: General error: 1827 Refused 'test-secret-value\\'s' (test-secret-value's)");
            }
        };

        try {
            (new Users($repeating, '%'))->createUser('alice_u', "test-secret-value's");
            $this->fail('the statement should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("1827 Refused '[password]' ([password])", $e->getMessage());
            $this->assertStringNotContainsString('test-secret-value', $e->getMessage());
        }
    }

    public function test_killing_sessions_quotes_the_user_name(): void
    {
        $pdo = $this->server();

        (new Users($pdo, '%'))->killSessions("al'ice");

        $this->assertSame([["KILL CONNECTION USER 'al''ice'@'%'", null, null]], $this->statements($pdo));
    }

    /**
     * A SQLite stand-in: `mysql.user` holds $users, every other statement lands in `statements` with its bindings, and
     * with $refuseKill a KILL is refused as a server without the privilege refuses it.
     *
     * @param  list<string>  $users
     */
    private function server(array $users = [], bool $refuseKill = false): PDO
    {
        $pdo = new class ($refuseKill) extends PDO {
            public function __construct(private bool $refuseKill)
            {
                parent::__construct('sqlite::memory:');
                $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                parent::exec('CREATE TABLE statements (query TEXT, first TEXT, second TEXT)');
                parent::exec("ATTACH DATABASE ':memory:' AS mysql");
                parent::exec("CREATE TABLE mysql.user (user TEXT, host TEXT DEFAULT '%', max_user_connections INTEGER DEFAULT 0)");
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT') || str_starts_with($query, 'INSERT INTO mysql.user')) {
                    return parent::prepare($query, $options);
                }

                $bound = array_fill(0, substr_count($query, '?'), '?');
                $values = array_pad($bound, 2, 'NULL');

                return parent::prepare('INSERT INTO statements VALUES ('.$this->quote($query).', '.implode(', ', $values).')');
            }

            public function exec(string $statement): int|false
            {
                if ($this->refuseKill && str_starts_with($statement, 'KILL')) {
                    throw new \PDOException('SQLSTATE[HY000]: General error: 1095 You are not owner of thread');
                }

                return parent::exec('INSERT INTO statements VALUES ('.$this->quote($statement).', NULL, NULL)');
            }
        };

        $insert = $pdo->prepare('INSERT INTO mysql.user (user) VALUES (?)');
        foreach ($users as $user) {
            $insert->execute([$user]);
        }

        return $pdo;
    }

    /** @return list<array{0: string, 1: ?string, 2: ?string}> */
    private function statements(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT query, first, second FROM statements ORDER BY rowid');

        return $statement === false ? [] : $statement->fetchAll(PDO::FETCH_NUM);
    }
}
