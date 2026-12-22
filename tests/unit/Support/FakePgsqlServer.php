<?php

namespace Tests\Support;

use App\System;
use App\System\Services\Pgsql;
use PDO;
use PDOStatement;

/**
 * Just enough of a PostgreSQL server to answer the statements
 * {@see Pgsql} sends: databases, roles, role membership, the default table
 * privileges of an owner role and TEMPORARY on a database. Every statement is
 * kept, with the database it was sent to, so a test can also assert on the SQL.
 */
final class FakePgsqlServer
{
    /** @var list<array{database: string, sql: string, params: list<mixed>}> */
    public array $statements = [];

    /** What a statement that is refused starts with. */
    public ?string $failOn = null;

    /** @var array<string, true> */
    public array $databases = [];

    /** @var array<string, array{login: bool, password: ?string}> */
    public array $roles = [];

    /** @var array<string, array<string, true>> role => members */
    public array $members = [];

    /** @var array<string, list<string>> database => roles beside its owner role that own something in it */
    public array $objectOwners = [];

    /** @var array<string, array<string, list<string>>> database => user => table privileges */
    public array $defaultTablePrivileges = [];

    /** @var array<string, array<string, true>> database => users holding TEMPORARY */
    public array $temporary = [];

    /** @var array<string, array<string, string>> database => user => role switched to */
    public array $roleSettings = [];

    public function pgsql(?System $system = null): Pgsql
    {
        return new Pgsql($system, fn (string $database): PDO => new FakePgsqlConnection($this, $database));
    }

    /** A System whose pgsql() talks to this server, for code that builds its own. */
    public function system(): System
    {
        $server = $this;

        return new class($server) extends System
        {
            public function __construct(private FakePgsqlServer $server) {}

            public function pgsql(): Pgsql
            {
                return $this->server->pgsql();
            }
        };
    }

    /** @return list<string> the statements sent, in order, without parameters */
    public function sql(): array
    {
        return array_map(static fn (array $s): string => $s['sql'], $this->statements);
    }

    /**
     * @param  list<mixed>  $params
     */
    public function run(string $database, string $sql, array $params = []): mixed
    {
        $this->statements[] = ['database' => $database, 'sql' => $sql, 'params' => $params];
        if ($this->failOn !== null && str_starts_with($sql, $this->failOn)) {
            throw new \RuntimeException('refused by the test');
        }

        if (preg_match('/^SELECT 1 FROM pg_catalog\.pg_database WHERE datname = \?$/', $sql)) {
            return isset($this->databases[$params[0]]) ? [1] : [];
        }
        if (preg_match('/^SELECT 1 FROM pg_catalog\.pg_roles WHERE rolname = \?$/', $sql)) {
            return isset($this->roles[$params[0]]) ? [1] : [];
        }
        if ($sql === 'SELECT rolpassword FROM pg_catalog.pg_authid WHERE rolname = ?') {
            $password = $this->roles[$params[0]]['password'] ?? null;

            return $password === null ? [] : [$password];
        }
        if (str_starts_with($sql, 'SELECT pg_catalog.pg_database_size(')) {
            return isset($this->databases[$params[0]]) ? [4096] : [];
        }
        if (str_starts_with($sql, 'SELECT pg_catalog.pg_terminate_backend(')) {
            return [];
        }
        if (str_contains($sql, 'FROM pg_catalog.pg_shdepend')) {
            return $this->objectOwners[$params[0]] ?? [];
        }
        if (str_starts_with($sql, 'SELECT r.rolname FROM pg_catalog.pg_auth_members')) {
            return array_keys(array_filter($this->members, static fn (array $members): bool => isset($members[$params[0]])));
        }
        if (str_contains($sql, 'FROM pg_catalog.pg_auth_members') && str_contains($sql, 'u.rolname = ?')) {
            return isset($this->members[$params[0]][$params[1]]) ? [1] : [];
        }
        if (str_contains($sql, 'FROM pg_catalog.pg_auth_members')) {
            return array_keys($this->members[$params[0]] ?? []);
        }
        if (str_contains($sql, 'FROM pg_catalog.pg_default_acl')) {
            return $this->defaultTablePrivileges[$database][$params[1]] ?? [];
        }
        if (str_contains($sql, "a.privilege_type = 'TEMPORARY'")) {
            return isset($this->temporary[$params[0]][$params[1]]) ? [1] : [];
        }

        $this->apply($database, $sql);

        return [];
    }

    private function apply(string $database, string $sql): void
    {
        $id = '"((?:[^"]|"")+)"';
        $m = [];
        match (true) {
            (bool) preg_match("/^CREATE ROLE {$id} NOLOGIN$/", $sql, $m) => $this->roles[self::name($m[1])] = ['login' => false, 'password' => null],
            (bool) preg_match("/^CREATE ROLE {$id} LOGIN PASSWORD '(.*)'$/s", $sql, $m) => $this->roles[self::name($m[1])] = ['login' => true, 'password' => str_replace("''", "'", $m[2])],
            (bool) preg_match("/^CREATE ROLE {$id} LOGIN$/", $sql, $m) => $this->roles[self::name($m[1])] = ['login' => true, 'password' => null],
            (bool) preg_match("/^ALTER ROLE {$id} PASSWORD '(.*)'$/s", $sql, $m) => $this->roles[self::name($m[1])]['password'] = str_replace("''", "'", $m[2]),
            (bool) preg_match("/^CREATE DATABASE {$id} OWNER {$id}$/", $sql, $m) => $this->databases[self::name($m[1])] = true,
            (bool) preg_match("/^DROP DATABASE IF EXISTS {$id} WITH \\(FORCE\\)$/", $sql, $m) => $this->dropDatabase(self::name($m[1])),
            (bool) preg_match("/^DROP ROLE IF EXISTS {$id}$/", $sql, $m) => $this->dropRole(self::name($m[1])),
            (bool) preg_match("/^ALTER DATABASE {$id} RENAME TO {$id}$/", $sql, $m) => $this->renameDatabase(self::name($m[1]), self::name($m[2])),
            (bool) preg_match("/^ALTER ROLE {$id} RENAME TO {$id}$/", $sql, $m) => $this->renameRole(self::name($m[1]), self::name($m[2])),
            (bool) preg_match("/^GRANT {$id} TO {$id}(?: WITH INHERIT (?:TRUE|FALSE), SET (?:TRUE|FALSE))?$/", $sql, $m) => $this->members[self::name($m[1])][self::name($m[2])] = true,
            (bool) preg_match("/^REVOKE {$id} FROM {$id}$/", $sql, $m) => $this->unsetMember(self::name($m[1]), self::name($m[2])),
            (bool) preg_match("/^ALTER ROLE {$id} IN DATABASE {$id} SET role = '(.*)'$/", $sql, $m) => $this->roleSettings[self::name($m[2])][self::name($m[1])] = $m[3],
            (bool) preg_match("/^ALTER ROLE {$id} IN DATABASE {$id} RESET role$/", $sql, $m) => $this->unsetSetting(self::name($m[2]), self::name($m[1])),
            (bool) preg_match("/^GRANT CONNECT, TEMPORARY ON DATABASE {$id} TO {$id}$/", $sql, $m) => $this->temporary[self::name($m[1])][self::name($m[2])] = true,
            (bool) preg_match("/^REVOKE ALL ON DATABASE {$id} FROM {$id}$/", $sql, $m) => $this->unsetTemporary(self::name($m[1]), self::name($m[2])),
            (bool) preg_match("/^ALTER DEFAULT PRIVILEGES FOR ROLE {$id} IN SCHEMA public GRANT (.+) ON TABLES TO {$id}$/", $sql, $m) => $this->defaultTablePrivileges[$database][self::name($m[3])] = explode(', ', $m[2]),
            (bool) preg_match("/^ALTER DEFAULT PRIVILEGES FOR ROLE {$id} IN SCHEMA public REVOKE ALL ON TABLES FROM {$id}$/", $sql, $m) => $this->unsetDefaults($database, self::name($m[2])),
            default => null,
        };
    }

    private static function name(string $quoted): string
    {
        return str_replace('""', '"', $quoted);
    }

    private function dropDatabase(string $name): void
    {
        unset($this->databases[$name], $this->defaultTablePrivileges[$name], $this->temporary[$name], $this->roleSettings[$name]);
    }

    private function dropRole(string $name): void
    {
        unset($this->roles[$name], $this->members[$name]);
        foreach ($this->members as $role => $members) {
            unset($this->members[$role][$name]);
        }
    }

    private function renameDatabase(string $from, string $to): void
    {
        unset($this->databases[$from]);
        $this->databases[$to] = true;
        foreach (['defaultTablePrivileges', 'temporary', 'roleSettings'] as $property) {
            if (isset($this->{$property}[$from])) {
                $this->{$property}[$to] = $this->{$property}[$from];
                unset($this->{$property}[$from]);
            }
        }
    }

    private function renameRole(string $from, string $to): void
    {
        $this->roles[$to] = $this->roles[$from];
        unset($this->roles[$from]);
        if (isset($this->members[$from])) {
            $this->members[$to] = $this->members[$from];
            unset($this->members[$from]);
        }
        foreach ($this->members as $role => $members) {
            if (isset($members[$from])) {
                unset($this->members[$role][$from]);
                $this->members[$role][$to] = true;
            }
        }
    }

    private function unsetMember(string $role, string $member): void
    {
        unset($this->members[$role][$member]);
    }

    private function unsetSetting(string $database, string $user): void
    {
        unset($this->roleSettings[$database][$user]);
    }

    private function unsetTemporary(string $database, string $user): void
    {
        unset($this->temporary[$database][$user]);
    }

    private function unsetDefaults(string $database, string $user): void
    {
        unset($this->defaultTablePrivileges[$database][$user]);
    }
}

/** @internal */
final class FakePgsqlConnection extends PDO
{
    public function __construct(private FakePgsqlServer $server, private string $database) {}

    public function exec(string $statement): int|false
    {
        $this->server->run($this->database, $statement);

        return 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakePgsqlStatement($this->server, $this->database, $query);
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'".str_replace("'", "''", $string)."'";
    }
}

/** @internal */
final class FakePgsqlStatement extends PDOStatement
{
    /** @var list<mixed> */
    private array $rows = [];

    public function __construct(private FakePgsqlServer $server, private string $database, private string $sql) {}

    public function execute(?array $params = null): bool
    {
        $rows = $this->server->run($this->database, $this->sql, array_values($params ?? []));
        $this->rows = is_array($rows) ? array_values($rows) : [];

        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->rows === [] ? false : array_shift($this->rows);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = $this->rows;
        $this->rows = [];

        return $rows;
    }
}
