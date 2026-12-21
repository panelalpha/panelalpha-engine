<?php

namespace App\System\Services\Mysql;

/**
 * What a MySQL copy produced: the source→destination names and the fresh credentials, held in memory for the
 * copy's next step only; a password here is never written to a task, a log or an API response. A container copy
 * also carries the PostgreSQL names it gets, which its files are pointed at.
 */
final class DatabaseCopyResult
{
    /**
     * @param  array<string, string>  $databases  source database => destination database
     * @param  array<string, string>  $users  source user => destination user
     * @param  array<string, string>  $passwords  destination user => password
     * @param  list<string>  $warnings
     * @param  array<string, string>  $pgsqlDatabases  source PostgreSQL database => destination database
     * @param  array<string, string>  $pgsqlUsers  source PostgreSQL role => destination role
     */
    public function __construct(
        public readonly array $databases = [],
        public readonly array $users = [],
        public readonly array $passwords = [],
        public readonly array $warnings = [],
        public readonly array $pgsqlDatabases = [],
        public readonly array $pgsqlUsers = [],
    ) {}

    /**
     * @param  list<string>  $warnings
     */
    public function withWarnings(array $warnings): self
    {
        return new self(
            $this->databases,
            $this->users,
            $this->passwords,
            [...$this->warnings, ...$warnings],
            $this->pgsqlDatabases,
            $this->pgsqlUsers,
        );
    }

    public function merge(self $other): self
    {
        return new self(
            [...$this->databases, ...$other->databases],
            [...$this->users, ...$other->users],
            [...$this->passwords, ...$other->passwords],
            [...$this->warnings, ...$other->warnings],
            [...$this->pgsqlDatabases, ...$other->pgsqlDatabases],
            [...$this->pgsqlUsers, ...$other->pgsqlUsers],
        );
    }

    public function hasPgsqlNames(): bool
    {
        return $this->pgsqlDatabases !== [] || $this->pgsqlUsers !== [];
    }

    /**
     * The copied databases as the `[{source, dest}]` a task details block carries.
     *
     * @return list<array{source: string, dest: string}>
     */
    public function databasePairs(): array
    {
        $pairs = [];
        foreach ($this->databases as $source => $dest) {
            $pairs[] = ['source' => $source, 'dest' => $dest];
        }

        return $pairs;
    }
}
