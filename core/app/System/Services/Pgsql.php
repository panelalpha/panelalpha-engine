<?php

namespace App\System\Services;

use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Support\JobBudget;
use App\Support\PgsqlFeature;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Privileged\RootEngineComposeLines;
use App\System\Services\Pgsql\Databases;
use App\System\Services\Pgsql\Privileges;
use App\System\Services\Pgsql\Users;
use Closure;
use PDO;
use RuntimeException;

/**
 * The shared PostgreSQL server every project's PostgreSQL databases live on,
 * the counterpart of {@see Mysql} for sites-pgsql.
 *
 * Each database is owned by a role of its own that nobody logs in as
 * ({@see ownerRole()}). A user given ALL PRIVILEGES joins that role and every
 * session it opens in the database runs as it, so whatever any of the
 * project's users creates there belongs to the database, not to whoever made
 * it, and the next user granted ALL PRIVILEGES can use it.
 */
class Pgsql
{
    public const SERVICE = 'sites-pgsql';

    public const PORT = '5432';

    public const MAINTENANCE_DATABASE = 'postgres';

    public const FALLBACK_HOST = 'database-pgsql.shared-hosting.palocal';

    public const OWNER_SUFFIX = ':owner';

    /**
     * A database's load role is its name plus this: the non-superuser login a dump of that database or a restore
     * into it runs as. A restore connects as it and SET ROLEs to the owner, so a function in the dump that RESETs
     * ROLE or SESSION AUTHORIZATION lands on a role that reaches only that database, not on the superuser the engine
     * authenticates as or another project's restore. Must match the broker's sites_pgsql_dump and sites_pgsql_restore.
     */
    public const LOAD_SUFFIX = ':load';

    /** PostgreSQL's identifier limit, in bytes. */
    public const MAX_IDENTIFIER_LENGTH = 63;

    private const DB_COMMAND_TIMEOUT = JobBudget::COMMAND_SECONDS;

    private const DUMP_TRAILER = '-- PostgreSQL database dump complete';

    /** @var array<string, PDO> */
    private array $connections = [];

    private ?int $timeout = null;

    /**
     * @param  ?Closure(string): PDO  $connect  opens a connection to the named database
     */
    public function __construct(
        private readonly ?EngineSystem $system = null,
        private readonly ?Closure $connect = null,
    ) {}

    /** Run dumps and restores on one job step's budget, so a long dump cannot outlast its job. */
    public function withTimeout(int $timeout): self
    {
        $clone = clone $this;
        $clone->timeout = $timeout;

        return $clone;
    }

    public function databases(): Databases
    {
        return new Databases($this);
    }

    public function users(): Users
    {
        return new Users($this);
    }

    public function privileges(): Privileges
    {
        return new Privileges($this);
    }

    /** One connection per database: grants on a schema and its tables are made from inside the database. */
    public function connection(string $database = self::MAINTENANCE_DATABASE): PDO
    {
        return $this->connections[$database] ??= $this->open($database);
    }

    /** Closes the connection to $database, which PostgreSQL requires before it drops or renames it. */
    public function disconnect(string $database): void
    {
        unset($this->connections[$database]);
    }

    public static function ownerRole(string $database): string
    {
        return $database.self::OWNER_SUFFIX;
    }

    public static function loadRole(string $database): string
    {
        return $database.self::LOAD_SUFFIX;
    }

    public static function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    public static function hostname(): string
    {
        $host = config('env.USERS_PGSQL_HOST');

        return is_string($host) && trim($host) !== '' ? trim($host) : self::FALLBACK_HOST;
    }

    /**
     * A plain SQL dump, without owners or grants, read as the database's {@see loadRole()} ({@see whileDumping()}): a
     * restore runs as the database's owner role and the engine puts the grants back itself. A dump that fails is removed.
     */
    public function dumpToGzip(string $name, string $dest): void
    {
        Mysql::assertDatabaseName($name);

        try {
            $this->whileDumping($name, fn () => $this->runInCore(
                $this->sitesPgsql()->sitesPgsqlDump($name).' | gzip -c > '.escapeshellarg($dest),
                'pg_dump failed',
            ));
            $this->assertDumpCompleted($name, $dest);
        } catch (\Throwable $e) {
            $this->discardDump($dest);
            throw $e;
        }
    }

    /**
     * Into an empty database: the caller drops and recreates it first
     * ({@see Databases::recreate()}), as a plain dump without `--clean` expects.
     */
    public function restoreFromGzip(string $name, string $sqlGzPath): void
    {
        Mysql::assertDatabaseName($name);
        $this->whileLoading($name, fn () => $this->runInCore(
            'gunzip -c '.escapeshellarg($sqlGzPath).' | '.$this->sitesPgsql()->sitesPgsqlRestore($name),
            'database restore failed'
        ));
    }

    /**
     * $name emptied and filled from the dump, with what each of $users held
     * on it before: dropping the database drops their grants with it.
     *
     * @param  list<string>  $users
     */
    public function replaceFromGzip(string $name, string $sqlGzPath, array $users): void
    {
        $this->replaceKeepingGrants($name, $users, fn () => $this->restoreFromGzip($name, $sqlGzPath));
    }

    /**
     * {@see replaceFromGzip()}, filled from the database $source instead of a dump.
     *
     * @param  list<string>  $users
     */
    public function replaceFromDatabase(string $name, string $source, array $users): void
    {
        $this->replaceKeepingGrants($name, $users, fn () => $this->copyDatabase($source, $name));
    }

    /** Streams $from into $to, which must exist and be empty, without staging a file: each read as its own load role. */
    public function copyDatabase(string $from, string $to): void
    {
        Mysql::assertDatabaseName($from);
        Mysql::assertDatabaseName($to);
        $this->whileDumping($from, fn () => $this->whileLoading(
            $to,
            fn () => $this->runInCore($this->sitesPgsql()->sitesPgsqlCopy($from, $to), 'database copy failed'),
        ));
    }

    /**
     * Runs $work with $database's {@see loadRole()} able to restore into it: a member of the owner role it SET ROLEs
     * to, with no right of its own and under every row security policy.
     *
     * @param  Closure(): mixed  $work
     */
    private function whileLoading(string $database, Closure $work): void
    {
        $this->asLoadRole($database, 'NOBYPASSRLS', [
            self::ownerRole($database) => 'INHERIT FALSE, SET TRUE',
        ], $work);
    }

    /**
     * Runs $work with $database's {@see loadRole()} able to read all of it: past row security, which makes pg_dump fail
     * on a table that forces it on its owner, and with what the owner role and each of the project's users that owns
     * something there may do. The rights are the load role's own, never the owner role's, as the project's sessions run
     * as that one.
     *
     * @param  Closure(): mixed  $work
     */
    private function whileDumping(string $database, Closure $work): void
    {
        $this->asLoadRole($database, 'BYPASSRLS', [
            self::ownerRole($database) => 'INHERIT TRUE, SET TRUE',
            ...array_fill_keys($this->usersOwningObjectsIn($database), 'INHERIT TRUE, SET FALSE'),
        ], $work);
    }

    /**
     * Runs $work with $database's {@see loadRole()} able to log in, and only for that dump or restore: the broker
     * authenticates as that non-superuser role, so it reads and writes nothing outside $database and nothing in a dump
     * can climb back to the superuser. The login, its rights and CONNECT are granted on the engine's own superuser
     * connection and taken away again afterwards, pass or fail, and a password the dump gave the role goes with them.
     * What a run that died left is taken away before the next one is granted.
     *
     * @param  array<string, string>  $memberships  role => the options it is granted to the load role with
     * @param  Closure(): mixed  $work
     */
    private function asLoadRole(string $database, string $rowSecurity, array $memberships, Closure $work): void
    {
        $this->createLoadRole($database);
        try {
            $this->revokeLoadRole($database);
            $this->grantLoadRole($database, $rowSecurity, $memberships);
            $work();
        } finally {
            $this->revokeLoadRole($database);
        }
    }

    private function createLoadRole(string $database): void
    {
        $pdo = $this->connection();
        $pdo->exec(
            'DO $do$ BEGIN IF NOT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = '
            .$pdo->quote(self::loadRole($database)).') THEN CREATE ROLE '.self::quoteIdentifier(self::loadRole($database))
            .' NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT; END IF; END $do$'
        );
    }

    /** @param  array<string, string>  $memberships  role => the options it is granted to the load role with */
    private function grantLoadRole(string $database, string $rowSecurity, array $memberships): void
    {
        $pdo = $this->connection();
        $role = self::quoteIdentifier(self::loadRole($database));
        $pdo->exec('ALTER ROLE '.$role.' LOGIN '.$rowSecurity.' PASSWORD NULL');
        $pdo->exec('GRANT CONNECT ON DATABASE '.self::quoteIdentifier($database).' TO '.$role);
        foreach ($memberships as $granted => $options) {
            $pdo->exec('GRANT '.self::quoteIdentifier((string) $granted).' TO '.$role.' WITH '.$options);
        }
    }

    private function revokeLoadRole(string $database): void
    {
        $pdo = $this->connection();
        $role = self::quoteIdentifier(self::loadRole($database));
        $pdo->exec('ALTER ROLE '.$role.' NOLOGIN NOBYPASSRLS PASSWORD NULL');
        foreach ($this->rolesGrantedTo(self::loadRole($database)) as $granted) {
            $pdo->exec('REVOKE '.self::quoteIdentifier($granted).' FROM '.$role);
        }
        $pdo->exec('REVOKE CONNECT ON DATABASE '.self::quoteIdentifier($database).' FROM '.$role);
    }

    /** @return list<string> */
    private function rolesGrantedTo(string $member): array
    {
        $query = $this->connection()->prepare(
            'SELECT r.rolname FROM pg_catalog.pg_auth_members m JOIN pg_catalog.pg_roles r ON r.oid = m.roleid '
            .'JOIN pg_catalog.pg_roles u ON u.oid = m.member WHERE u.rolname = ?'
        );
        $query->execute([$member]);

        return array_values(array_filter($query->fetchAll(PDO::FETCH_COLUMN), is_string(...)));
    }

    /**
     * The users of $database's project that own something in it, as one does that made a table after SET ROLE NONE. A
     * role of another project that does is left out: no project's dump runs with another's rights.
     *
     * @return list<string>
     */
    private function usersOwningObjectsIn(string $database): array
    {
        $query = $this->connection()->prepare(
            'SELECT DISTINCT r.rolname FROM pg_catalog.pg_shdepend d JOIN pg_catalog.pg_database b ON b.oid = d.dbid '
            .'JOIN pg_catalog.pg_roles r ON r.oid = d.refobjid '
            ."WHERE b.datname = ? AND d.deptype = 'o' AND d.refclassid = 'pg_catalog.pg_authid'::pg_catalog.regclass "
            .'AND NOT r.rolsuper AND r.rolname <> ?'
        );
        $query->execute([$database, self::ownerRole($database)]);
        $owners = $query->fetchAll(PDO::FETCH_COLUMN);
        if ($owners === []) {
            return [];
        }

        $project = PgsqlDatabase::query()->where('database', $database)->value('user_id');

        return array_values(PgsqlUser::query()->where('user_id', $project)->whereIn('user', $owners)
            ->pluck('user')->map(strval(...))->all());
    }

    /**
     * @param  list<string>  $users
     * @param  Closure(): void  $fill
     */
    private function replaceKeepingGrants(string $name, array $users, Closure $fill): void
    {
        $held = $this->privileges()->onDatabase($name, $users);
        $this->databases()->recreate($name);
        $fill();
        foreach ($held as $user => $privileges) {
            $this->privileges()->updatePrivileges($user, $name, $privileges);
        }
    }

    /** pg_dump writes its `\unrestrict` line after the trailer, so the trailer is looked for near the end, not on the last line. */
    private function assertDumpCompleted(string $name, string $dest): void
    {
        $tail = $this->runInCore('gzip -cd '.escapeshellarg($dest).' | tail -n 20', 'pg_dump failed');
        if (! str_contains($tail, self::DUMP_TRAILER)) {
            throw new RuntimeException("pg_dump failed: the dump of {$name} is incomplete");
        }
    }

    private function discardDump(string $dest): void
    {
        try {
            $this->runInCore('rm -f '.escapeshellarg($dest), 'removing a failed dump failed');
        } catch (\Throwable) {
        }
    }

    /** Core has no PostgreSQL client tools; sites-pgsql has its own, matching its server. */
    private function sitesPgsql(): RootEngineComposeLines
    {
        return Privileged::engineComposeLines($this->system()->engineDirPath());
    }

    private function runInCore(string $command, string $failurePrefix): string
    {
        $process = $this->system()->runProcess(['bash', '-c', 'set -o pipefail; '.$command], [], $this->timeout ?? self::DB_COMMAND_TIMEOUT);
        if (! $process->isSuccessful()) {
            $message = $process->getErrorOutput() ?: $process->getOutput();
            throw new RuntimeException($failurePrefix.': '.trim($message));
        }

        return $process->getOutput();
    }

    private function system(): EngineSystem
    {
        return $this->system ?? throw new RuntimeException('PostgreSQL dump/restore requires an Engine System');
    }

    private function open(string $database): PDO
    {
        if ($this->connect !== null) {
            return ($this->connect)($database);
        }

        $host = self::configString('env.USERS_PGSQL_HOST', self::FALLBACK_HOST);
        $user = self::configString('env.USERS_PGSQL_USERNAME', 'postgres');
        $pass = self::configString('env.USERS_PGSQL_PASSWORD', '');
        if ($pass === '') {
            $pass = app(PgsqlFeature::class)->password() ?? '';
        }

        $pdo = new PDO('pgsql:host='.$host.';port='.self::PORT.';dbname='.$database, $user, $pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // A project database's owner can ALTER DATABASE ... SET search_path; without
        // this that setting would steer the engine's superuser session to tenant
        // schemas and let an unqualified catalog function resolve to a tenant one.
        // A session SET overrides the database default and the engine controls
        // every statement on this connection, so it runs first.
        $pdo->exec('SET search_path = pg_catalog');

        return $pdo;
    }

    private static function configString(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
