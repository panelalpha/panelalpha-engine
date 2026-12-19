<?php

namespace App\System\Services\Mysql;

use App\Exceptions\MysqlUserMissingException;
use App\Exceptions\MysqlUserRefusedException;
use Exception;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use PDO;

class Privileges
{
    private const DATABASE_GRANT_TARGET = '/^`((?:[^`]|``)+)`\.\*$/';

    /** A table of a database, or a routine: `db`.`t`, PROCEDURE `db`.`p`, FUNCTION `db`.`f`. */
    private const OBJECT_GRANT_TARGET = '/^(?:(?:PROCEDURE|FUNCTION) )?`((?:[^`]|``)+)`\.`(?:[^`]|``)+`$/';

    public function __construct(
        protected PDO $pdo,
        protected string $host,
    ) {}

    /**
     * REVOKE 'IF EXISTS'... doesn't work in mariadb
     */
    public function revokeIfExists(string $user, string $database): void
    {
        foreach ($this->databaseGrantTargetsOn($user, $database) as $on) {
            StatementRefusal::guard(
                fn () => $this->execFlushed("REVOKE ALL ON {$on} FROM `{$user}`@'{$this->host}'"),
                "Revoking the privileges of MySQL user '{$user}' on '{$database}'",
            );
        }
    }

    /**
     * $database as a database-level grant target. MariaDB reads `_` and `%` there as wildcards, also inside backticks,
     * so `abc__app` would also cover another project's `abcb_app`.
     */
    public static function grantTarget(string $database): string
    {
        return '`'.strtr($database, ['\\' => '\\\\', '_' => '\\_', '%' => '\\%', '`' => '``']).'`.*';
    }

    /**
     * The database-level grants $user holds on $database, as SHOW GRANTS writes them, so each is revoked exactly as it
     * was granted: escaped, or with the wildcards of a grant made before they were escaped.
     *
     * @return list<string>
     */
    private function databaseGrantTargetsOn(string $user, string $database): array
    {
        $query = StatementRefusal::guard(fn () => $this->grantsOf($user), "Reading the privileges of MySQL user '{$user}'");
        if ($query === null) {
            return [];
        }

        $targets = [];
        while ($res = $query->fetch()) {
            if (! is_array($res) || ! is_string($res[0] ?? null) || Str::betweenFirst($res[0], 'GRANT ', ' ON ') === 'USAGE') {
                continue;
            }
            $on = Str::betweenFirst($res[0], ' ON ', " TO `{$user}`@`{$this->host}`");
            if (self::databaseOf($on) === $database) {
                $targets[] = $on;
            }
        }

        return $targets;
    }

    /**
     * Every grant $user holds on $database, for a revoke of all of them or a database that goes: the one on the database
     * and those on its tables, columns and routines. Revoked on the database alone, the user would keep reading its
     * tables, and MySQL would apply the grant again to a database created later under the same name.
     */
    public function revokeAllOnDatabase(string $user, string $database): void
    {
        $this->revokeIfExists($user, $database);
        foreach ($this->objectGrantsOn($user, $database) as [$privileges, $on]) {
            StatementRefusal::guard(
                fn () => $this->execFlushed("REVOKE {$privileges} ON {$on} FROM `{$user}`@'{$this->host}'"),
                "Revoking the privileges of MySQL user '{$user}' on {$on}",
            );
        }
    }

    /**
     * The grants $user holds on a table, column or routine of $database, as SHOW GRANTS writes them, so each is revoked
     * exactly as it was granted.
     *
     * @return list<array{0: string, 1: string}> the privileges and what they are on
     */
    private function objectGrantsOn(string $user, string $database): array
    {
        $query = StatementRefusal::guard(fn () => $this->grantsOf($user), "Reading the privileges of MySQL user '{$user}'");
        if ($query === null) {
            return [];
        }

        $grants = [];
        while ($res = $query->fetch()) {
            if (! is_array($res) || ! is_string($res[0] ?? null)) {
                continue;
            }
            $on = Str::betweenFirst($res[0], ' ON ', " TO `{$user}`@`{$this->host}`");
            if (preg_match(self::OBJECT_GRANT_TARGET, $on, $match) !== 1 || str_replace('``', '`', $match[1]) !== $database) {
                continue;
            }
            $grants[] = [Str::betweenFirst($res[0], 'GRANT ', ' ON '), $on];
        }

        return $grants;
    }

    /**
     * Every privilege $user holds, on every database, table and routine as well as globally: REVOKE ALL ON *.* takes
     * the global ones alone and leaves each database the user was granted.
     */
    public function revokeAll(string $user): void
    {
        StatementRefusal::guard(
            fn () => $this->execFlushed("REVOKE ALL PRIVILEGES, GRANT OPTION FROM `{$user}`@'{$this->host}'"),
            "Revoking every privilege of MySQL user '{$user}'",
        );
    }

    /**
     * A GRANT the server refuses puts the user's previous privileges on $database back: the REVOKE before it has
     * already run, and a site whose user was left with none answers 500 until someone grants them again.
     *
     * @throws MysqlUserMissingException when sites-db no longer has $user, which a GRANT must never create
     */
    public function updatePrivileges(string $user, string $database, string $privileges): void
    {
        (new Users($this->pdo, $this->host))->refuseMissing($user);
        $previous = $this->showPrivileges($user)[$database] ?? null;
        $this->revokeIfExists($user, $database);
        try {
            $this->grant($user, $database, $privileges);
        } catch (MysqlUserRefusedException $refused) {
            if ($previous !== null) {
                try {
                    $this->grant($user, $database, $previous);
                } catch (MysqlUserRefusedException) {
                    // The refusal of the requested grant is the answer; the server is refusing grants altogether.
                }
            }
            throw $refused;
        }
    }

    /**
     * Grants $user again, escaped, each database it holds through a target with live `_`/`%` wildcards; grants already
     * escaped, and names with no wildcard, are left alone.
     *
     * @return list<string> the databases granted again
     */
    public function escapeWildcardGrants(string $user): array
    {
        $databases = $this->wildcardGrantDatabases($user);
        $held = $databases === [] ? [] : array_intersect_key($this->showPrivileges($user), array_flip($databases));
        foreach ($held as $database => $privileges) {
            $this->updatePrivileges($user, (string) $database, $privileges);
        }

        return array_map('strval', array_keys($held));
    }

    /** @return list<string> */
    private function wildcardGrantDatabases(string $user): array
    {
        $query = StatementRefusal::guard(fn () => $this->grantsOf($user), "Reading the privileges of MySQL user '{$user}'");
        if ($query === null) {
            return [];
        }

        $databases = [];
        while ($res = $query->fetch()) {
            if (! is_array($res) || ! is_string($res[0] ?? null) || Str::betweenFirst($res[0], 'GRANT ', ' ON ') === 'USAGE') {
                continue;
            }
            $on = Str::betweenFirst($res[0], ' ON ', " TO `{$user}`@`{$this->host}`");
            $database = self::databaseOf($on);
            if ($database !== null && $on !== self::grantTarget($database)) {
                $databases[] = $database;
            }
        }

        return array_values(array_unique($databases));
    }

    /** @throws MysqlUserRefusedException */
    private function grant(string $user, string $database, string $privileges): void
    {
        $conn = new Connection($this->pdo);
        StatementRefusal::guard(
            function () use ($conn, $user, $database, $privileges): void {
                $conn->statement("GRANT {$privileges} ON ".self::grantTarget($database)." TO \"{$user}\"@'{$this->host}'");
                $conn->statement('FLUSH PRIVILEGES');
            },
            "Granting {$privileges} on '{$database}' to MySQL user '{$user}'",
        );
    }

    /**
     * @return array<string,string>
     *
     * @throws MysqlUserRefusedException
     */
    public function showPrivileges(string $user): array
    {
        $query = StatementRefusal::guard(fn () => $this->grantsOf($user), "Reading the privileges of MySQL user '{$user}'");

        return $query === null ? [] : $this->grantedDatabases($query, $user);
    }

    /** SHOW GRANTS run, or null for a user with no grant at all. */
    private function grantsOf(string $user): ?\PDOStatement
    {
        $query = $this->pdo->prepare("SHOW GRANTS FOR `{$user}`@`{$this->host}`");
        try {
            $query->execute();
        } catch (Exception $e) {
            if (Str::contains($e->getMessage(), 'There is no such grant defined')) {
                return null;
            }
            throw $e;
        }

        return $query;
    }

    private function execFlushed(string $statement): void
    {
        $this->pdo->exec($statement);
        $this->pdo->exec('FLUSH PRIVILEGES');
    }

    /**
     * @return array<string,string>
     */
    private function grantedDatabases(\PDOStatement $query, string $user): array
    {
        $privileges = [];
        while ($res = $query->fetch()) {
            if (
                ! is_array($res)
                || ! array_key_exists(0, $res)
                || ! is_string($res[0])
            ) {
                continue;
            }
            $privs = Str::betweenFirst($res[0], 'GRANT ', ' ON ');
            if ($privs === 'USAGE') {
                continue;
            }
            $on = Str::betweenFirst($res[0], ' ON ', " TO `{$user}`@`{$this->host}`");
            $db = self::databaseOf($on);
            if ($db !== null) {
                $privileges[$db] = $privs;
            }
        }

        return $privileges;
    }

    /** The database a grant is on, its wildcard escapes read back, or null for a table, a routine or every database. */
    private static function databaseOf(string $on): ?string
    {
        if (preg_match(self::DATABASE_GRANT_TARGET, $on, $match) !== 1) {
            return null;
        }

        return preg_replace('/\\\\(.)/s', '$1', str_replace('``', '`', $match[1])) ?? $match[1];
    }
}
