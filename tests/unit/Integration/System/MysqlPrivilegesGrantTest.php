<?php

namespace Tests\Integration\System;

use App\System\Services\Mysql\Privileges;
use PDO;
use PDOStatement;
use Tests\TestCase;

/**
 * Granting a user a database replaces what it held there; revoking all clears every grant.
 */
class MysqlPrivilegesGrantTest extends TestCase
{
    public function test_a_new_grant_replaces_the_one_the_user_held_on_the_database(): void
    {
        $executed = [];
        $privileges = $this->privileges(['GRANT SELECT ON `alice_db`.* TO `alice_u`@`%`'], $executed);

        $privileges->updatePrivileges('alice_u', 'alice_db', 'ALL PRIVILEGES');

        $this->assertSame([
            "REVOKE ALL ON `alice_db`.* FROM `alice_u`@'%'",
            'FLUSH PRIVILEGES',
            'GRANT ALL PRIVILEGES ON `alice\_db`.* TO "alice_u"@\'%\'',
            'FLUSH PRIVILEGES',
        ], $executed);
    }

    public function test_a_first_grant_revokes_nothing(): void
    {
        $executed = [];
        $privileges = $this->privileges(['GRANT USAGE ON *.* TO `alice_u`@`%`'], $executed);

        $privileges->updatePrivileges('alice_u', 'alice_db', 'SELECT, INSERT');

        $this->assertSame([
            'GRANT SELECT, INSERT ON `alice\_db`.* TO "alice_u"@\'%\'',
            'FLUSH PRIVILEGES',
        ], $executed);
    }

    /**
     * MariaDB reads `_` and `%` in a database grant as wildcards, also inside backticks: `abc__app` would also cover
     * another project's `abcb_app`.
     */
    public function test_a_grant_escapes_the_wildcards_of_the_database_name(): void
    {
        $executed = [];
        $privileges = $this->privileges(['GRANT USAGE ON *.* TO `abc_u1`@`%`'], $executed);

        $privileges->updatePrivileges('abc_u1', 'abc__app', 'ALL PRIVILEGES');
        $privileges->updatePrivileges('abc_u1', 'abc%', 'SELECT');

        $this->assertSame([
            'GRANT ALL PRIVILEGES ON `abc\_\_app`.* TO "abc_u1"@\'%\'',
            'FLUSH PRIVILEGES',
            'GRANT SELECT ON `abc\%`.* TO "abc_u1"@\'%\'',
            'FLUSH PRIVILEGES',
        ], $executed);
    }

    public function test_an_escaped_grant_is_replaced_as_it_is_listed(): void
    {
        $executed = [];
        $privileges = $this->privileges(['GRANT SELECT ON `abc\_\_app`.* TO `abc_u1`@`%`'], $executed);

        $privileges->updatePrivileges('abc_u1', 'abc__app', 'ALL PRIVILEGES');

        $this->assertSame([
            'REVOKE ALL ON `abc\_\_app`.* FROM `abc_u1`@\'%\'',
            'FLUSH PRIVILEGES',
            'GRANT ALL PRIVILEGES ON `abc\_\_app`.* TO "abc_u1"@\'%\'',
            'FLUSH PRIVILEGES',
        ], $executed);
    }

    /** A grant whose `_` still reads as a wildcard is granted again escaped, with the privileges it held. */
    public function test_a_wildcard_grant_is_granted_again_escaped(): void
    {
        $executed = [];
        $privileges = $this->privileges([
            'GRANT USAGE ON *.* TO `abc_u1`@`%`',
            'GRANT SELECT, INSERT ON `abc__app`.* TO `abc_u1`@`%`',
            'GRANT ALL PRIVILEGES ON `abcapp`.* TO `abc_u1`@`%`',
        ], $executed);

        $escaped = $privileges->escapeWildcardGrants('abc_u1');

        $this->assertSame(['abc__app'], $escaped);
        $this->assertSame([
            'REVOKE ALL ON `abc__app`.* FROM `abc_u1`@\'%\'',
            'FLUSH PRIVILEGES',
            'GRANT SELECT, INSERT ON `abc\_\_app`.* TO "abc_u1"@\'%\'',
            'FLUSH PRIVILEGES',
        ], $executed);
    }

    public function test_escaped_grants_and_names_without_a_wildcard_are_left_alone(): void
    {
        $executed = [];
        $privileges = $this->privileges([
            'GRANT USAGE ON *.* TO `abc_u1`@`%`',
            'GRANT ALL PRIVILEGES ON `abc\_\_app`.* TO `abc_u1`@`%`',
            'GRANT ALL PRIVILEGES ON `abcapp`.* TO `abc_u1`@`%`',
            'GRANT SELECT ON `abc\_\_app`.`t` TO `abc_u1`@`%`',
        ], $executed);

        $this->assertSame([], $privileges->escapeWildcardGrants('abc_u1'));
        $this->assertSame([], $executed);
    }

    public function test_revoking_all_clears_every_grant_of_the_user(): void
    {
        $executed = [];
        $privileges = $this->privileges([], $executed);

        $privileges->revokeAll('alice_u');

        $this->assertSame(["REVOKE ALL PRIVILEGES, GRANT OPTION FROM `alice_u`@'%'", 'FLUSH PRIVILEGES'], $executed);
    }

    /**
     * A Privileges whose user exists and whose `SHOW GRANTS` answers with $grantLines; every other statement is recorded in $executed.
     *
     * @param  list<string>  $grantLines
     * @param  list<string>  $executed
     */
    private function privileges(array $grantLines, array &$executed): Privileges
    {
        $pdo = new class ($grantLines, $executed) extends PDO {
            /**
             * @param  list<string>  $grantLines
             * @param  list<string>  $executed
             */
            public function __construct(private array $grantLines, private array &$executed)
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_starts_with($query, 'SELECT 1 FROM mysql.user')) {
                    return parent::prepare('SELECT ?');
                }
                if (! str_starts_with($query, 'SHOW GRANTS')) {
                    $this->executed[] = $query;

                    return parent::prepare('SELECT 1');
                }

                $rows = array_map(fn (string $line): string => 'SELECT '.$this->quote($line), $this->grantLines);

                return parent::prepare($rows === [] ? 'SELECT 1 WHERE 0' : implode(' UNION ALL ', $rows));
            }

            public function exec(string $statement): int|false
            {
                $this->executed[] = $statement;

                return 0;
            }
        };

        return new Privileges($pdo, '%');
    }
}
