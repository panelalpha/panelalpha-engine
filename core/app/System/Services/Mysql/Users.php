<?php

namespace App\System\Services\Mysql;

use App\Exceptions\MysqlUserRefusedException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDO;

class Users
{
    public function __construct(
        protected PDO $pdo,
        protected string $host,
    ) {}

    public function userExists(string $name): bool
    {
        $conn = new Connection($this->pdo);
        $query = 'SELECT 1 FROM mysql.user WHERE user = ?';
        $result = $conn->select($query, [$name]);

        return ! empty($result);
    }

    /** Whether $name exists and signs in first with mysql_native_password, the method a copy's import can add to. */
    public function signsInNatively(string $name): bool
    {
        $conn = new Connection($this->pdo);
        $query = "SELECT JSON_VALUE(Priv, '$.plugin') AS plugin FROM mysql.global_priv WHERE User = ? AND Host = ?";
        $row = $conn->selectOne($query, [$name, $this->host]);

        return is_object($row) && ($row->plugin ?? null) === 'mysql_native_password';
    }

    public function createUser(string $name, string $password): void
    {
        $conn = new Connection($this->pdo);
        $query = "CREATE USER ?@'{$this->host}' IDENTIFIED BY ?";
        self::refusable(fn () => $conn->statement($query, [$name, $password]), "Creating MySQL user '{$name}'", $password);
    }

    public function deleteUser(string $name): void
    {
        $conn = new Connection($this->pdo);
        $query = "DROP USER ?@'{$this->host}'";
        self::refusable(fn () => $conn->statement($query, [$name]), "Deleting MySQL user '{$name}'");
    }

    public function renameUser(string $name, string $newName): void
    {
        $conn = new Connection($this->pdo);
        $query = "RENAME USER ?@'{$this->host}' TO ?@'{$this->host}'";
        self::refusable(fn () => $conn->statement($query, [$name, $newName]), "Renaming MySQL user '{$name}' to '{$newName}'");
    }

    /** Closes every open connection of the user; one with none is no error. */
    public function killSessions(string $name): void
    {
        $this->pdo->exec('KILL CONNECTION USER '.$this->pdo->quote($name)."@'{$this->host}'");
    }

    public function changeUserPassword(string $name, string $password): void
    {
        $conn = new Connection($this->pdo);
        $query = "ALTER USER ?@'{$this->host}' IDENTIFIED BY ?";
        self::refusable(fn () => $conn->statement($query, [$name, $password]), "Changing the password of MySQL user '{$name}'", $password);
        $conn->statement('FLUSH PRIVILEGES');
    }

    /**
     * A failed statement's message quotes its SQL with the bindings filled in, the password among them; only the server's reason is kept.
     *
     * @throws MysqlUserRefusedException
     */
    private static function refusable(callable $statement, string $what, string $password = ''): void
    {
        try {
            $statement();
        } catch (QueryException $e) {
            throw new MysqlUserRefusedException("{$what} failed: ".self::serverReason($e, $password), 0);
        }
    }

    /** The server's reason quotes the statement it was sent from a syntax error on, the password in it; neither is kept. */
    private static function serverReason(QueryException $e, string $password): string
    {
        $reason = preg_replace("/ near '.*/s", '', $e->getPrevious()?->getMessage() ?? 'the database server refused it.') ?? '';

        return $password === '' ? $reason : str_replace([$password, addslashes($password)], '[password]', $reason);
    }
}
