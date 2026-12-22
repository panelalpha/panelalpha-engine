<?php

namespace App\System\Services\Mysql;

use App\Exceptions\MysqlUserMissingException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

class Users
{
    /** One site holding every connection it can still leaves most of sites-db's max_connections to the others and the engine. */
    public const int MAX_USER_CONNECTIONS = 50;

    private const string CAPPED = ' WITH MAX_USER_CONNECTIONS '.self::MAX_USER_CONNECTIONS;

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

    /** @throws MysqlUserMissingException */
    public function refuseMissing(string $name): void
    {
        if (! StatementRefusal::guard(fn () => $this->userExists($name), "Looking up MySQL user '{$name}'")) {
            throw new MysqlUserMissingException($name);
        }
    }

    /** Whether $name exists and signs in first with mysql_native_password, the method a copy's import can add to. */
    public function signsInNatively(string $name): bool
    {
        $conn = new Connection($this->pdo);
        $query = "SELECT JSON_VALUE(Priv, '$.plugin') AS plugin FROM mysql.global_priv WHERE User = ? AND Host = ?";
        $row = $conn->selectOne($query, [$name, $this->host]);

        return is_object($row) && ($row->plugin ?? null) === 'mysql_native_password';
    }

    /**
     * Whether sites-db can give $name a sign-in of its own for a load: it exists, is not locked, and signs in first with
     * mysql_native_password. A suspended project's accounts are locked: MariaDB stores that as a JSON true, which
     * JSON_VALUE reads as 1.
     */
    public function canLoadAs(string $name): bool
    {
        $conn = new Connection($this->pdo);
        $query = "SELECT JSON_VALUE(Priv, '$.plugin') AS plugin, JSON_VALUE(Priv, '$.account_locked') AS locked "
            .'FROM mysql.global_priv WHERE User = ? AND Host = ?';
        $row = $conn->selectOne($query, [$name, $this->host]);

        return is_object($row) && ($row->plugin ?? null) === 'mysql_native_password' && ! in_array((string) ($row->locked ?? ''), ['1', 'true'], true);
    }

    /**
     * How $name signs in: its authentication plugin and the hash that plugin keeps (null when it keeps none, as
     * unix_socket does), or null when the user does not exist. The hash is enough to make the same login again
     * without knowing the password behind it.
     *
     * @return array{plugin: string, hash: ?string}|null
     */
    public function authentication(string $name): ?array
    {
        $conn = new Connection($this->pdo);
        $query = "SELECT JSON_VALUE(Priv, '$.plugin') AS plugin, JSON_VALUE(Priv, '$.authentication_string') AS hash "
            .'FROM mysql.global_priv WHERE User = ? AND Host = ?';
        $row = $conn->selectOne($query, [$name, $this->host]);
        if (! is_object($row)) {
            return null;
        }
        $hash = $row->hash ?? null;

        return [
            'plugin' => is_string($row->plugin ?? null) ? $row->plugin : '',
            'hash' => is_string($hash) && $hash !== '' ? $hash : null,
        ];
    }

    /**
     * The mysql_native_password hash $name signs in with, or null when it signs in some other way or does not exist: the
     * one credential another user can be given without knowing the password behind it.
     */
    public function nativePasswordHash(string $name): ?string
    {
        $login = $this->authentication($name);

        return $login !== null && $login['plugin'] === 'mysql_native_password' ? $login['hash'] : null;
    }

    /** A user that signs in with the password $hash is the mysql_native_password hash of. */
    public function createUserFromNativeHash(string $name, string $hash): void
    {
        $conn = new Connection($this->pdo);
        $query = "CREATE USER ?@'{$this->host}' IDENTIFIED VIA mysql_native_password USING ?".self::CAPPED;
        StatementRefusal::guard(fn () => $conn->statement($query, [$name, $hash]), "Creating MySQL user '{$name}'", $hash);
    }

    public function createUser(string $name, string $password): void
    {
        $conn = new Connection($this->pdo);
        $query = "CREATE USER ?@'{$this->host}' IDENTIFIED BY ?".self::CAPPED;
        StatementRefusal::guard(fn () => $conn->statement($query, [$name, $password]), "Creating MySQL user '{$name}'", $password);
    }

    /**
     * Caps the users on the host made before the cap, which may open connections without limit. A limit set on a user by
     * hand is kept, and root is the engine's own.
     *
     * @return list<string> the users capped
     */
    public function capUncapped(): array
    {
        $conn = new Connection($this->pdo);
        $query = "SELECT User AS name FROM mysql.user WHERE Host = ? AND max_user_connections = 0 AND User NOT IN ('', 'root') ORDER BY User";
        $capped = [];
        foreach ($conn->select($query, [$this->host]) as $row) {
            $name = (string) $row->name;
            $alter = "ALTER USER ?@'{$this->host}'".self::CAPPED;
            StatementRefusal::guard(fn () => $conn->statement($alter, [$name]), "Capping the connections of MySQL user '{$name}'");
            $capped[] = $name;
        }

        return $capped;
    }

    /**
     * DROP USER refuses new sign-ins only: a connection the user already had kept running with its privileges until it
     * closed, so those are ended after the drop, when none can open again. Ending them cannot undo the drop, so a
     * failure to is logged rather than failing the delete.
     */
    public function deleteUser(string $name): void
    {
        $conn = new Connection($this->pdo);
        $query = "DROP USER IF EXISTS ?@'{$this->host}'";
        StatementRefusal::guard(fn () => $conn->statement($query, [$name]), "Deleting MySQL user '{$name}'");

        try {
            $this->killSessions($name);
        } catch (Throwable $e) {
            Log::warning('The open sessions of a deleted MySQL user could not be ended', ['user' => $name, 'error' => $e->getMessage()]);
        }
    }

    public function renameUser(string $name, string $newName): void
    {
        $this->refuseMissing($name);
        $conn = new Connection($this->pdo);
        $query = "RENAME USER ?@'{$this->host}' TO ?@'{$this->host}'";
        StatementRefusal::guard(fn () => $conn->statement($query, [$name, $newName]), "Renaming MySQL user '{$name}' to '{$newName}'");
    }

    /**
     * A locked account refuses new sign-ins only; the connections it already has keep running until
     * {@see killSessions()} ends them. A user the server no longer has is nothing to lock.
     */
    public function setLocked(string $name, bool $locked): void
    {
        $conn = new Connection($this->pdo);
        $query = "ALTER USER IF EXISTS ?@'{$this->host}' ACCOUNT ".($locked ? 'LOCK' : 'UNLOCK');
        StatementRefusal::guard(fn () => $conn->statement($query, [$name]), ($locked ? 'Locking' : 'Unlocking')." MySQL user '{$name}'");
    }

    /** Closes every open connection of the user; one with none is no error. */
    public function killSessions(string $name): void
    {
        $this->pdo->exec('KILL CONNECTION USER '.$this->pdo->quote($name)."@'{$this->host}'");
    }

    public function changeUserPassword(string $name, string $password): void
    {
        $this->refuseMissing($name);
        $conn = new Connection($this->pdo);
        $query = "ALTER USER ?@'{$this->host}' IDENTIFIED BY ?";
        StatementRefusal::guard(fn () => $conn->statement($query, [$name, $password]), "Changing the password of MySQL user '{$name}'", $password);
        $conn->statement('FLUSH PRIVILEGES');
    }
}
