<?php

namespace App\System\Services;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\Support\JobBudget;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Privileged\RootEngineComposeLines;
use App\System\Project\Backup\RestoredDatabaseOwner;
use App\System\Project\Dind\AppDatabase;
use App\System\Projects;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\ImportAccount;
use App\System\Services\Mysql\ImportOutput;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Mysql\Tables;
use App\System\Services\Mysql\Users;
use PDO;
use RuntimeException;

class Mysql
{
    /** The server's own databases, which no project may name. */
    public const RESERVED_DATABASES = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    /**
     * Below the job's own budget, so a long dump/restore fails through this
     * timeout and cleans up before the job's alarm SIGKILLs the worker.
     */
    private const DB_COMMAND_TIMEOUT = JobBudget::COMMAND_SECONDS;

    private ?PDO $pdo = null;

    /** @var string */
    protected $host = '%';

    public function __construct(
        private readonly ?EngineSystem $system = null,
        private ?int $timeout = null,
    ) {}

    /** Run this connection on one job step's budget, so a long dump cannot outlast its job. */
    public function withTimeout(int $timeout): self
    {
        $clone = clone $this;
        $clone->timeout = $timeout;

        return $clone;
    }

    public function databases(): Databases
    {
        return new Databases($this->pdo());
    }

    public function users(): Users
    {
        return new Users($this->pdo(), $this->host);
    }

    public function privileges(): Privileges
    {
        return new Privileges($this->pdo(), $this->host);
    }

    public function tables(): Tables
    {
        return new Tables($this->pdo());
    }

    /**
     * A dump that fails is removed, so no caller can mistake a partial file for
     * a rollback or a backup.
     */
    public function dumpToGzip(string $name, string $dest, ?string $table = null): void
    {
        self::assertDatabaseName($name);
        if ($table !== null) {
            self::assertTableName($table);
        }

        try {
            $this->runInCore($this->sitesDb()->sitesDbDump($name, $table).' | gzip -c > '.escapeshellarg($dest), 'mysqldump failed');
            $this->assertDumpCompleted($table ?? $name, $dest);
        } catch (\Throwable $e) {
            $this->discardDump($dest);
            throw $e;
        }
    }

    private function discardDump(string $dest): void
    {
        try {
            $this->runInCore('rm -f '.escapeshellarg($dest), 'removing a failed dump failed');
        } catch (\Throwable $ignored) {
        }
    }

    public function dumpIsComplete(string $dest): bool
    {
        try {
            $this->assertDumpCompleted(basename($dest), $dest);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * A dump cut short still gzips cleanly; only a finished one ends with `-- Dump completed`.
     */
    private function assertDumpCompleted(string $name, string $dest): void
    {
        $last = trim($this->runInCore('gzip -cd '.escapeshellarg($dest).' | tail -n 1', 'mysqldump failed'));
        if (! str_starts_with($last, '-- Dump completed')) {
            throw new RuntimeException("mysqldump failed: the dump of {$name} is incomplete");
        }
    }

    /**
     * Each table of a dump is dropped and created empty before its rows are loaded under LOCK TABLES, and a site still
     * serving requests can write a row in between (WordPress puts back `cron` in `wp_options` on the next page load).
     * An INSERT of the dump's own row then failed the restore with a duplicate key; loaded as REPLACE, the backup's row
     * wins. Every row of a dump statement starts its line, so only statements are rewritten.
     */
    private const ROWS_REPLACE = "sed -e 's/^INSERT INTO /REPLACE INTO /'";

    /** How much of one line of a failed client's output the reason keeps. */
    private const REASON_LINE_MAX = 300;

    /** A dump of $name loaded back into it as {@see loadAccount()} picks, its rows as REPLACE. */
    public function restoreFromGzip(User $owner, string $name, string $sqlGzPath): void
    {
        $this->loadFromGzip($owner, $name, $name, $sqlGzPath, self::ROWS_REPLACE.' | ');
    }

    /** A dump of $from loaded into $to as copyInSitesDb() loads a stream, as {@see loadAccount()} picks. */
    public function restoreCopyFromGzip(User $owner, string $from, string $to, string $sqlGzPath): void
    {
        $this->loadFromGzip($owner, $from, $to, $sqlGzPath, '');
    }

    private function loadFromGzip(User $owner, string $from, string $to, string $sqlGzPath, string $filter): void
    {
        self::assertDatabaseName($from);
        self::assertDatabaseName($to);
        $account = $this->loadAccount($owner, $to);
        $this->runInCore(
            'gunzip -c '.escapeshellarg($sqlGzPath).' | '.$filter.$this->sitesDb()->sitesDbRestoreCopy($from, $to, $account->user),
            'database restore failed',
        );
    }

    /**
     * The account a load into $database signs in as, limited to $database for the load: importAccount()'s, else another
     * user of $owner's, as a database made again after a delete has nobody granted on it and what the dump defines is
     * given to the account. One sites-db makes for the load when all are locked or sign in some other way than
     * mysql_native_password, which sites-db cannot add a sign-in to. Refused before anything runs unless $database is
     * $owner's.
     *
     * @throws RuntimeException
     */
    public function loadAccount(User $owner, string $database): ImportAccount
    {
        RestoredDatabaseOwner::refuseUnlessOwnedBy($owner, $database, MysqlDatabase::class, self::RESERVED_DATABASES);
        $account = $this->importAccount($owner, $database);
        if ($account->user !== '' && $this->users()->canLoadAs($account->user)) {
            return $account;
        }

        return ImportAccount::choose($database, array_fill_keys($this->loadableUsers($owner), ''));
    }

    /** @return list<string> $owner's users sites-db can give a sign-in for a load */
    private function loadableUsers(User $owner): array
    {
        $names = array_filter($owner->mysqlUsers()->pluck('user')->all(), is_string(...));

        return array_values(array_filter($names, fn (string $name): bool => $this->users()->canLoadAs($name)));
    }

    /**
     * What the shell command $source prints, loaded into $database as $account with every DEFINER given to it: a copy
     * whose source is the target itself, so no schema name is rewritten.
     */
    public function importInto(string $database, string $source, ImportAccount $account): ImportOutput
    {
        self::assertDatabaseName($database);
        try {
            $output = $this->runInCore(
                $source.' | '.$this->sitesDb()->sitesDbRestoreCopy($database, $database, $account->user),
                'database import failed',
            );
        } catch (RuntimeException $e) {
            throw self::namedImportRefusal($e);
        }

        return ImportOutput::parse($output);
    }

    /**
     * The client runs with LOCAL INFILE off, so a dump's LOAD DATA LOCAL INFILE stops the import with an error that
     * does not name the statement it refused.
     */
    private static function namedImportRefusal(RuntimeException $e): RuntimeException
    {
        if (preg_match('/ERROR (1148|4166) \(/', $e->getMessage()) !== 1) {
            return $e;
        }

        return new RuntimeException(
            'database import failed: the dump runs LOAD DATA LOCAL INFILE, which an import does not run: a dump loads '
            .'its rows with INSERT statements. '.substr($e->getMessage(), strlen('database import failed: ')),
            0,
            $e,
        );
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $host = self::configString('env.USERS_DB_HOST', 'localhost');
        $user = self::configString('env.USERS_DB_USERNAME', 'root');
        $pass = self::configString('env.USERS_DB_PASSWORD', '');

        $this->pdo = new PDO("mysql:host={$host}", $user, $pass);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $this->pdo;
    }

    private static function configString(string $key, string $default): string
    {
        $value = config($key);

        return is_string($value) ? $value : $default;
    }

    /** Streams $from, or only its $table, into $to inside sites-db, imported as $account and every DEFINER given to it. */
    public function copyInSitesDb(string $from, string $to, ?string $table, ImportAccount $account, string $failurePrefix): void
    {
        $this->runInCore($this->sitesDb()->sitesDbCopy($from, $to, $table, $account->user), $failurePrefix);
    }

    /**
     * The account a copy into $database imports as: a container project's application database's own; else the one of
     * $owner's users granted on it that ImportAccount::choose() picks; a temporary one when none is. A classic project's
     * database may be called `<prefix>app` too, with no account of that name.
     */
    public function importAccount(User $owner, string $database): ImportAccount
    {
        if (Projects::isDind($owner) && $database === AppDatabase::nameFor($owner)) {
            return new ImportAccount($database);
        }

        return ImportAccount::choose($database, $this->privilegesOn($owner, $database));
    }

    /** @return array<string, string> each of $owner's users granted on $database => its privileges there */
    private function privilegesOn(User $owner, string $database): array
    {
        $granted = [];
        foreach ($owner->mysqlUsers()->pluck('user') as $user) {
            $privileges = is_string($user) ? ($this->privileges()->showPrivileges($user)[$database] ?? null) : null;
            if ($privileges !== null) {
                $granted[$user] = $privileges;
            }
        }

        return $granted;
    }

    public function dropTableInSitesDb(User $owner, string $database, string $table): void
    {
        $account = $this->loadAccount($owner, $database);
        $this->runInCore($this->sitesDb()->sitesDbDropTable($database, $table, $account->user), 'table drop failed');
    }

    /** Core has no MySQL client, so this runs in sites-db. */
    private function sitesDb(): RootEngineComposeLines
    {
        return Privileged::engineComposeLines($this->system()->engineDirPath());
    }

    /** pipefail, so a failing dump is not hidden by gzip's success. */
    private function runInCore(string $command, string $failurePrefix): string
    {
        $process = $this->system()->runProcess(['bash', '-c', 'set -o pipefail; '.$command], [], $this->commandTimeout());
        if (! $process->isSuccessful()) {
            throw new RuntimeException($failurePrefix.': '.self::failureReason($process->getErrorOutput() ?: $process->getOutput()));
        }

        return $process->getOutput();
    }

    /**
     * Why a dump, restore or import failed, without the statements a client can print beside its error: a restore's
     * output can hold the rows it was fed, and the reason is stored on the backup and served on every read of it. The
     * client's own `ERROR nnnn (state)` lines when there are any, else the last lines; each cut to a few hundred
     * characters.
     */
    public static function failureReason(string $output): string
    {
        preg_match_all('/ERROR \d+ \([0-9A-Z]+\)[^\n]*/', $output, $errors);
        $lines = $errors[0] !== []
            ? $errors[0]
            : array_slice(array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $line): bool => $line !== '')), -3);

        return implode("\n", array_map(
            static fn (string $line): string => mb_strimwidth(trim($line), 0, self::REASON_LINE_MAX, '…'),
            $lines,
        ));
    }

    private function commandTimeout(): int
    {
        return $this->timeout ?? self::DB_COMMAND_TIMEOUT;
    }

    private function system(): EngineSystem
    {
        return $this->system ?? throw new RuntimeException('Mysql dump/restore requires an Engine System');
    }

    /** The grammar every database name this engine copies must satisfy. */
    public static function isValidDatabaseName(string $name): bool
    {
        return preg_match('/^[A-Za-z_-][A-Za-z0-9_-]*$/D', $name) === 1;
    }

    public static function assertDatabaseName(string $name): void
    {
        if (! self::isValidDatabaseName($name)) {
            throw new RuntimeException('Invalid database name');
        }
    }

    /** The grammar every table name this engine copies must satisfy. */
    public static function isValidTableName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_$]+$/', $name) === 1;
    }

    public static function assertTableName(string $name): void
    {
        if (! self::isValidTableName($name)) {
            throw new RuntimeException('Invalid table name');
        }
    }
}
