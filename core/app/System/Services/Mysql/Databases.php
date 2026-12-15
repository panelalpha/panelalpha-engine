<?php

namespace App\System\Services\Mysql;

use App\Exceptions\MysqlDatabaseInUseException;
use Illuminate\Database\Connection;
use PDO;

class Databases
{
    /**
     * How long a drop or rename a client asked for waits for a table another connection holds: well inside the half
     * minute a panel waits for the answer.
     */
    public const CLIENT_LOCK_WAIT_SECONDS = 10;

    /** MySQL's ER_LOCK_WAIT_TIMEOUT, also raised when a metadata lock is not granted within lock_wait_timeout. */
    private const LOCK_WAIT_TIMEOUT = 1205;

    private ?int $lockWaitSeconds = null;

    public function __construct(
        protected PDO $pdo,
    ) {}

    /**
     * A drop or table rename that waits at most $seconds for a table another connection holds, then fails with
     * {@see MysqlDatabaseInUseException} having changed nothing. The server's own wait is a day, so a caller that had
     * given up long before saw the database dropped once the lock was released.
     */
    public function waitingForLocksAtMost(int $seconds): static
    {
        $bounded = clone $this;
        $bounded->lockWaitSeconds = max(1, $seconds);

        return $bounded;
    }

    /**
     * An exact match: as a LIKE pattern, `_` and `%` in the name matched other databases. information_schema compares
     * without regard to case, and two names that differ only in case are two databases, so the name is compared here.
     */
    public function databaseExists(string $name): bool
    {
        $conn = new Connection($this->pdo);
        $rows = $conn->select('SELECT schema_name AS name FROM information_schema.schemata WHERE schema_name = ?', [$name]);

        return in_array($name, array_map(static fn (object $row): string => (string) $row->name, $rows), true);
    }

    public function createDatabase(string $name): void
    {
        $query = "CREATE DATABASE `{$name}`";

        $this->pdo->exec($query);
    }

    /**
     * A database that is already gone is no failure: two deletes of one database at once both pass the record check,
     * and the second drop then finds nothing, which a plain DROP answers with an error (a 500 to the API caller).
     *
     * @throws MysqlDatabaseInUseException
     */
    public function deleteDatabase(string $name): void
    {
        $this->execWaitingForLocks("DROP DATABASE IF EXISTS `{$name}`", $name);
    }

    /**
     * The base tables of a database. Views are not tables here: they are moved
     * by a copy, not by a metadata-only RENAME TABLE.
     *
     * @return list<string>
     */
    public function tables(string $name): array
    {
        $conn = new Connection($this->pdo);
        $rows = $conn->select(
            'SELECT table_name AS name FROM information_schema.tables '
                ."WHERE table_schema = ? AND table_type = 'BASE TABLE' ORDER BY table_name",
            [$name]
        );

        return array_map(static fn (object $row): string => (string) $row->name, $rows);
    }

    /** A view, trigger, routine or event, none of which RENAME TABLE carries. */
    public function hasObjectsBeyondTables(string $name): bool
    {
        return $this->objectExists('information_schema.views', 'table_schema', $name)
            || $this->objectExists('information_schema.triggers', 'trigger_schema', $name)
            || $this->objectExists('information_schema.routines', 'routine_schema', $name)
            || $this->objectExists('information_schema.events', 'event_schema', $name);
    }

    /**
     * One atomic, metadata-only statement; the destination database must exist.
     *
     * @param  list<string>  $tables
     *
     * @throws MysqlDatabaseInUseException
     */
    public function renameTables(string $from, string $to, array $tables): void
    {
        $moves = [];
        foreach ($tables as $table) {
            $moves[] = self::quoteIdentifier($from).'.'.self::quoteIdentifier($table)
                .' TO '.self::quoteIdentifier($to).'.'.self::quoteIdentifier($table);
        }

        $this->execWaitingForLocks('RENAME TABLE '.implode(', ', $moves), $from);
    }

    /**
     * SET STATEMENT scopes the wait to this one statement, so the shared connection keeps its own for the next. A
     * statement that times out waiting has changed nothing: the locks are all taken before any table is touched.
     *
     * @throws MysqlDatabaseInUseException
     */
    private function execWaitingForLocks(string $statement, string $database): void
    {
        $seconds = $this->lockWaitSeconds;
        if ($seconds === null) {
            $this->pdo->exec($statement);

            return;
        }

        try {
            $this->pdo->exec("SET STATEMENT lock_wait_timeout={$seconds} FOR {$statement}");
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === self::LOCK_WAIT_TIMEOUT) {
                throw new MysqlDatabaseInUseException($database, $seconds, $e);
            }
            throw $e;
        }
    }

    private function objectExists(string $table, string $schemaColumn, string $name): bool
    {
        $conn = new Connection($this->pdo);

        return $conn->selectOne("SELECT 1 FROM {$table} WHERE {$schemaColumn} = ? LIMIT 1", [$name]) !== null;
    }

    private static function quoteIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    /**
     * What a project's databases take together, in one query: data and indexes as information_schema reports them.
     *
     * @param  list<string>  $names
     */
    public function totalSize(array $names): int
    {
        if ($names === []) {
            return 0;
        }

        $conn = new Connection($this->pdo);
        $placeholders = implode(', ', array_fill(0, count($names), '?'));
        $row = $conn->selectOne(
            "SELECT SUM(data_length + index_length) AS size FROM information_schema.tables WHERE table_schema IN ({$placeholders})",
            $names,
        );
        $size = is_object($row) ? ($row->size ?? null) : null;

        return is_numeric($size) ? (int) $size : 0;
    }

    public function getDatabaseSize(string $name): int
    {
        $conn = new Connection($this->pdo);
        $query = 'SELECT SUM(data_length + index_length) AS size FROM information_schema.tables WHERE table_schema = ?';
        $result = $conn->select($query, [$name]);
        $firstKey = array_key_first($result);
        if (
            $firstKey !== null
            && is_object($result[$firstKey])
            && (is_string($result[$firstKey]->size) || is_int($result[$firstKey]->size))
        ) {
            return (int) $result[$firstKey]->size;
        }

        return 0;
    }
}
