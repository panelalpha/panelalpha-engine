<?php

namespace App\System\Services\Mysql;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;

/**
 * Table-level reads a selective push and its diff need: the tables of one
 * database, and the two statements that say whether a table differs.
 */
class Tables
{
    public function __construct(
        protected PDO $pdo,
    ) {}

    /**
     * @return list<string>
     */
    public function names(string $database): array
    {
        $conn = new Connection($this->pdo);
        $rows = $conn->select(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES '
            .'WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME',
            [$database, 'BASE TABLE']
        );

        $names = [];
        foreach ($rows as $row) {
            $names[] = (string) $row->name;
        }

        return $names;
    }

    public function exists(string $database, string $table): bool
    {
        return in_array($table, $this->names($database), true);
    }

    public function createStatement(string $database, string $table): ?string
    {
        $rows = (new Connection($this->pdo))->select(
            'SHOW CREATE TABLE '.self::quote($database).'.'.self::quote($table)
        );
        if ($rows === []) {
            return null;
        }

        $row = (array) $rows[0];

        return isset($row['Create Table']) ? (string) $row['Create Table'] : null;
    }

    public function checksum(string $database, string $table): ?string
    {
        $rows = (new Connection($this->pdo))->select(
            'CHECKSUM TABLE '.self::quote($database).'.'.self::quote($table)
        );
        if ($rows === []) {
            return null;
        }

        $row = (array) $rows[0];
        $checksum = $row['Checksum'] ?? null;

        return is_scalar($checksum) && (string) $checksum !== '' ? (string) $checksum : null;
    }

    /**
     * Each base table of $database and its rows, counted while $seconds last and taken from the server's estimate after
     * that, so a large database cannot hold a job past its budget.
     *
     * @return array<string, array{rows: int, exact: bool}>
     */
    public function rowCounts(string $database, float $seconds): array
    {
        $conn = new Connection($this->pdo);
        $tables = $conn->select(
            'SELECT TABLE_NAME AS name, TABLE_ROWS AS estimate FROM information_schema.TABLES '
            .'WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME',
            [$database, 'BASE TABLE']
        );

        $deadline = microtime(true) + $seconds;
        $counts = [];
        foreach ($tables as $table) {
            $name = (string) $table->name;
            $left = $deadline - microtime(true);
            $rows = $left > 0 ? $this->count($conn, $database, $name, $left) : null;
            $counts[$name] = $rows === null
                ? ['rows' => (int) $table->estimate, 'exact' => false]
                : ['rows' => $rows, 'exact' => true];
        }

        return $counts;
    }

    private function count(Connection $conn, string $database, string $table, float $seconds): ?int
    {
        try {
            $row = $conn->selectOne(sprintf(
                'SET STATEMENT max_statement_time = %.3F FOR SELECT COUNT(*) AS n FROM %s.%s',
                max($seconds, 0.001),
                self::quote($database),
                self::quote($table),
            ));
        } catch (QueryException|PDOException) {
            return null;
        }

        return is_object($row) && is_numeric($row->n ?? null) ? (int) $row->n : null;
    }

    /** A MySQL identifier, quoted for SQL text: any backtick in it is doubled. */
    public static function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
