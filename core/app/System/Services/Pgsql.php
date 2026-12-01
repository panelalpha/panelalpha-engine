<?php

namespace App\System\Services;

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
     * A plain SQL dump, without owners or grants: a restore runs as the
     * database's owner role and the engine puts the grants back itself.
     * A dump that fails is removed.
     */
    public function dumpToGzip(string $name, string $dest): void
    {
        Mysql::assertDatabaseName($name);

        try {
            $this->runInCore($this->sitesPgsql()->sitesPgsqlDump($name).' | gzip -c > '.escapeshellarg($dest), 'pg_dump failed');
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
        $this->runInCore(
            'gunzip -c '.escapeshellarg($sqlGzPath).' | '.$this->sitesPgsql()->sitesPgsqlRestore($name),
            'database restore failed'
        );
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

    /** Streams $from into $to, which must exist and be empty, without staging a file. */
    public function copyDatabase(string $from, string $to): void
    {
        Mysql::assertDatabaseName($from);
        Mysql::assertDatabaseName($to);
        $this->runInCore($this->sitesPgsql()->sitesPgsqlCopy($from, $to), 'database copy failed');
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

        return $pdo;
    }

    private static function configString(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
