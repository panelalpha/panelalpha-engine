<?php

namespace App\System\Services\Pgsql;

use App\System\Services\Pgsql;

class Databases
{
    public function __construct(
        private readonly Pgsql $pgsql,
    ) {}

    public function databaseExists(string $name): bool
    {
        $query = $this->pgsql->connection()->prepare('SELECT 1 FROM pg_catalog.pg_database WHERE datname = ?');
        $query->execute([$name]);

        return $query->fetchColumn() !== false;
    }

    /**
     * The database, its owner role, and no access for anyone else: PostgreSQL
     * lets every role connect to a new database unless PUBLIC is revoked.
     */
    public function createDatabase(string $name): void
    {
        $pdo = $this->pgsql->connection();
        $owner = Pgsql::quoteIdentifier(Pgsql::ownerRole($name));
        if (! $this->pgsql->users()->userExists(Pgsql::ownerRole($name))) {
            $pdo->exec("CREATE ROLE {$owner} NOLOGIN");
        }
        $database = Pgsql::quoteIdentifier($name);
        $pdo->exec("CREATE DATABASE {$database} OWNER {$owner}");
        $pdo->exec("REVOKE ALL ON DATABASE {$database} FROM PUBLIC");
    }

    /** Sessions still open on it are ended; its grants and role settings go with it, and so do its owner and load roles. */
    public function deleteDatabase(string $name): void
    {
        $this->pgsql->disconnect($name);
        $pdo = $this->pgsql->connection();
        $pdo->exec('DROP DATABASE IF EXISTS '.Pgsql::quoteIdentifier($name).' WITH (FORCE)');
        $pdo->exec('DROP ROLE IF EXISTS '.Pgsql::quoteIdentifier(Pgsql::loadRole($name)));
        $pdo->exec('DROP ROLE IF EXISTS '.Pgsql::quoteIdentifier(Pgsql::ownerRole($name)));
    }

    /** Empty again under the same owner role, keeping the role's memberships. */
    public function recreate(string $name): void
    {
        $this->pgsql->disconnect($name);
        $pdo = $this->pgsql->connection();
        $pdo->exec('DROP DATABASE IF EXISTS '.Pgsql::quoteIdentifier($name).' WITH (FORCE)');
        $this->createDatabase($name);
    }

    /**
     * A rename is metadata only, but PostgreSQL refuses it while anyone is
     * connected, so new connections are refused and open ones ended first.
     */
    public function renameDatabase(string $from, string $to): void
    {
        $this->pgsql->disconnect($from);
        $pdo = $this->pgsql->connection();
        $quotedFrom = Pgsql::quoteIdentifier($from);
        $pdo->exec("ALTER DATABASE {$quotedFrom} ALLOW_CONNECTIONS false");
        try {
            $terminate = $pdo->prepare('SELECT pg_catalog.pg_terminate_backend(pid) FROM pg_catalog.pg_stat_activity WHERE datname = ? AND pid <> pg_catalog.pg_backend_pid()');
            $terminate->execute([$from]);
            $pdo->exec("ALTER DATABASE {$quotedFrom} RENAME TO ".Pgsql::quoteIdentifier($to));
        } catch (\Throwable $e) {
            $pdo->exec("ALTER DATABASE {$quotedFrom} ALLOW_CONNECTIONS true");
            throw $e;
        }
        $pdo->exec('ALTER DATABASE '.Pgsql::quoteIdentifier($to).' ALLOW_CONNECTIONS true');
        $pdo->exec('ALTER ROLE '.Pgsql::quoteIdentifier(Pgsql::ownerRole($from))
            .' RENAME TO '.Pgsql::quoteIdentifier(Pgsql::ownerRole($to)));
        if ($this->pgsql->users()->userExists(Pgsql::loadRole($from))) {
            $pdo->exec('ALTER ROLE '.Pgsql::quoteIdentifier(Pgsql::loadRole($from))
                .' RENAME TO '.Pgsql::quoteIdentifier(Pgsql::loadRole($to)));
        }
        $this->pgsql->privileges()->repointMembers($to);
    }

    public function getDatabaseSize(string $name): int
    {
        $query = $this->pgsql->connection()->prepare('SELECT pg_catalog.pg_database_size(datname) FROM pg_catalog.pg_database WHERE datname = ?');
        $query->execute([$name]);
        $size = $query->fetchColumn();

        return is_numeric($size) ? (int) $size : 0;
    }
}
