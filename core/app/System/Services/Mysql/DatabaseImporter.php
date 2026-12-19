<?php

namespace App\System\Services\Mysql;

use App\Exceptions\NotFoundException;
use App\Jobs\ImportMysqlDatabase;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System\Privileged;
use App\System\Services\Mysql;
use RuntimeException;

/**
 * Loads a plain SQL dump from the project home into one of the project's databases. The file is read as the project's
 * Linux account and imported as its {@see SsoAccount}, granted the target database alone for the import, so the dump
 * reaches nothing else.
 */
class DatabaseImporter
{
    public function __construct(
        private readonly Mysql $mysql,
        private readonly SsoAccount $account,
    ) {}

    /** Queue the import and return its task. */
    public static function queue(User $user, MysqlDatabase $database, string $file): Task
    {
        $task = Task::start(
            jobType: ImportMysqlDatabase::class,
            queue: 'default',
            username: $user->username,
            details: [
                'action' => 'mysql_database_import',
                'database' => $database->database,
                'file' => $file,
            ],
        );
        ImportMysqlDatabase::dispatch($user->username, $database->database, $file)->attachTask($task);

        return $task;
    }

    /** Tables listed one per line in the task log; a database with more is summed up. */
    private const TABLES_LOGGED = 50;

    /** How long the rows imported are counted before the server's estimates stand in. */
    private const COUNT_SECONDS = 30.0;

    /**
     * The queued import: the project and its database are looked up again, since either may be gone by now.
     *
     * @param  ?callable(string, string): void  $log  a task log line and its level
     */
    public function importByName(string $username, string $database, string $file, ?callable $log = null): void
    {
        $user = User::findByUsername($username)
            ?? throw new NotFoundException("Project '{$username}' not found.", User::class);
        // A suspend refuses while an import is queued or running, but one queued just as the project was suspended
        // would still write into it.
        if ($user->isSuspended()) {
            throw new RuntimeException("Project '{$username}' was suspended before the import started. Nothing was imported.");
        }
        /** @var ?MysqlDatabase $row */
        $row = $user->mysqlDatabases()->getQuery()->where('database', $database)->first();
        if ($row === null) {
            throw new NotFoundException("MySQL database '{$database}' not found.", MysqlDatabase::class);
        }

        $this->import($user, $row, $file, $log);
    }

    /**
     * $file is the regular file the dump resolved to inside the home; the read refuses it if a link has taken its
     * place since, and a DEFINER in the dump becomes the SSO account, so nothing it creates runs as anyone else.
     *
     * @param  ?callable(string, string): void  $log  a task log line and its level
     */
    public function import(User $user, MysqlDatabase $database, string $file, ?callable $log = null): void
    {
        Mysql::assertDatabaseName($database->database);
        [$uid, $gid] = $user->linuxIds();
        $read = Privileged::account()->readRegularFile($uid, $gid, $file);
        $account = new ImportAccount($this->account->provision($user, $database->database));

        try {
            if ($log !== null) {
                $log("Importing {$file} into {$database->database} as the MySQL user {$account->user}", 'info');
            }
            try {
                $output = $this->mysql->importInto(
                    $database->database,
                    implode(' ', array_map('escapeshellarg', $read)),
                    $account,
                );
            } catch (RuntimeException $e) {
                throw self::unreadable($e, $file);
            }
            $this->makeDroppedAgain($user, $database->database);
        } finally {
            $this->account->endImport($user);
        }

        if ($log !== null) {
            $this->logRows($database->database, $log);
            $this->logWarnings($output, $log);
        }
    }

    /** The account reads the dump through a descriptor the broker opened, so the read's own error names /proc/self/fd/N. */
    private static function unreadable(RuntimeException $e, string $file): RuntimeException
    {
        if (preg_match('/(?:^|\s)cat: \S+: Permission denied$/m', $e->getMessage()) !== 1) {
            return $e;
        }

        return new RuntimeException(
            "database import failed: the project's account cannot read {$file} (Permission denied). Nothing was imported.",
            0,
            $e,
        );
    }

    /**
     * The import account holds every privilege on the database it imports into, DROP included, so a dump's DROP DATABASE
     * can remove it. It is made again, empty, so the engine lists no database that is gone, and the import fails.
     *
     * @throws RuntimeException naming the databases the dump dropped
     */
    private function makeDroppedAgain(User $user, string $target): void
    {
        $databases = $this->mysql->databases();
        $names = array_unique([$target, ...$user->mysqlDatabases->map(static fn (MysqlDatabase $row): string => (string) $row->database)->all()]);
        $dropped = array_values(array_filter($names, static fn (string $name): bool => ! $databases->databaseExists($name)));
        if ($dropped === []) {
            return;
        }

        $notMade = [];
        foreach ($dropped as $name) {
            try {
                $databases->createDatabase($name);
            } catch (\Throwable) {
                $notMade[] = $name;
            }
        }

        throw new RuntimeException(sprintf(
            'database import failed: the dump dropped %s (DROP DATABASE). %s Import a dump that does not drop its database.',
            implode(', ', $dropped),
            $notMade === []
                ? (count($dropped) === 1 ? 'It was created again, empty.' : 'They were created again, empty.')
                : 'Could not create again: '.implode(', ', $notMade).'.',
        ));
    }

    /** @param callable(string, string): void $log */
    private function logRows(string $database, callable $log): void
    {
        try {
            $counts = $this->mysql->tables()->rowCounts($database, self::COUNT_SECONDS);
        } catch (\Throwable) {
            $log("Imported into {$database}; its tables could not be counted", 'warning');

            return;
        }

        $total = array_sum(array_column($counts, 'rows'));
        $estimated = in_array(false, array_column($counts, 'exact'), true);
        $log(sprintf(
            'Imported into %s: %d %s, %s%d %s',
            $database,
            count($counts),
            count($counts) === 1 ? 'table' : 'tables',
            $estimated ? 'about ' : '',
            $total,
            $total === 1 ? 'row' : 'rows',
        ), 'info');

        foreach (array_slice($counts, 0, self::TABLES_LOGGED, true) as $table => $count) {
            $log(sprintf('%s: %s%d %s', $table, $count['exact'] ? '' : 'about ', $count['rows'], $count['rows'] === 1 ? 'row' : 'rows'), 'info');
        }
        if (count($counts) > self::TABLES_LOGGED) {
            $log(sprintf('%d more tables', count($counts) - self::TABLES_LOGGED), 'info');
        }
    }

    /** @param callable(string, string): void $log */
    private function logWarnings(ImportOutput $output, callable $log): void
    {
        if ($output->warningCount === 0) {
            $log('No warnings', 'info');

            return;
        }

        $log(sprintf('%d %s', $output->warningCount, $output->warningCount === 1 ? 'warning' : 'warnings'), 'warning');
        foreach ($output->warnings as $warning) {
            $log($warning, 'warning');
        }
        if ($output->warningCount > count($output->warnings)) {
            $log(sprintf('%d more warnings', $output->warningCount - count($output->warnings)), 'warning');
        }
    }
}
