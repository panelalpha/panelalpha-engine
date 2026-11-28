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

    public function __construct(
        protected PDO $pdo,
        protected string $host,
    ) {}

    /**
     * REVOKE 'IF EXISTS'... doesn't work in mariadb
     */
    public function revokeIfExists(string $user, string $database): void
    {
        $showPrivileges = $this->showPrivileges($user);
        if (! empty($showPrivileges[$database])) {
            StatementRefusal::guard(
                fn () => $this->execFlushed("REVOKE ALL ON `{$database}`.* FROM `{$user}`@'{$this->host}'"),
                "Revoking the privileges of MySQL user '{$user}' on '{$database}'",
            );
        }
    }

    public function revokeAll(string $user): void
    {
        StatementRefusal::guard(
            fn () => $this->execFlushed("REVOKE ALL ON *.* FROM `{$user}`@'{$this->host}'"),
            "Revoking every privilege of MySQL user '{$user}'",
        );
    }

    /** @throws MysqlUserMissingException when sites-db no longer has $user, which a GRANT must never create */
    public function updatePrivileges(string $user, string $database, string $privileges): void
    {
        (new Users($this->pdo, $this->host))->refuseMissing($user);
        $this->revokeIfExists($user, $database);
        $conn = new Connection($this->pdo);
        StatementRefusal::guard(
            function () use ($conn, $user, $database, $privileges): void {
                $conn->statement("GRANT {$privileges} ON `{$database}`.* TO \"{$user}\"@'{$this->host}'");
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

    /** The database a grant is on, or null when the grant is on a table, a routine or every database. */
    private static function databaseOf(string $on): ?string
    {
        if (preg_match(self::DATABASE_GRANT_TARGET, $on, $match) !== 1) {
            return null;
        }

        return str_replace('``', '`', $match[1]);
    }
}
