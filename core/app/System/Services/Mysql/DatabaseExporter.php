<?php

namespace App\System\Services\Mysql;

use App\Jobs\ExportMysqlDatabase;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System\Privileged\Exchange;
use App\System\Project;
use App\System\Services\Mysql;

/**
 * Writes one database of a project to a gzip dump inside the project's home,
 * where the account owns it and can download it, and takes the account's deploy
 * lock while the dump is read so a rename or a push cannot move it underneath.
 */
class DatabaseExporter
{
    /** The directory of the home an export lands in. */
    public const DIRECTORY = 'exports';

    private const SUFFIX = '.sql.gz';

    /** The dump is staged in the exchange directory, so no root write lands where the account can plant a link. */
    private const STAGE_PREFIX = 'pa-db-export-';

    /** A dump holds the application's data: only the account reads it. */
    private const FILE_MODE = '0600';

    private const DIRECTORY_MODE = '0700';

    public function __construct(
        private readonly Mysql $mysql,
        private readonly Project $project,
    ) {}

    /** Queue the export and return its task. */
    public static function queue(User $user, MysqlDatabase $database, ?string $table): Task
    {
        $task = Task::start(
            jobType: ExportMysqlDatabase::class,
            queue: 'default',
            username: $user->username,
            details: [
                'action' => 'mysql_database_export',
                'database' => $database->database,
                'table' => $table,
            ],
        );
        ExportMysqlDatabase::dispatch($user->username, $database->database, $table)->attachTask($task);

        return $task;
    }

    public function export(MysqlDatabase $database, ?string $table = null): DatabaseExportResult
    {
        $name = $database->database;
        Mysql::assertDatabaseName($name);
        if ($table !== null) {
            Mysql::assertTableName($table);
        }

        $this->assertRoomFor($name);

        $lock = DeployLock::acquireFor($this->project->username(), DeployLock::HOLDER_DB_EXPORT);

        try {
            return $this->dump($name, $table, $this->destinationPath($name, $table));
        } finally {
            $lock->release();
        }
    }

    /** Free space must cover the dump before it is written, not after it has filled the disk. */
    private function assertRoomFor(string $database): void
    {
        $this->project->system()->filesystem()->assertFreeSpace(
            $this->mysql->databases()->getDatabaseSize($database)
        );
    }

    /**
     * `~/exports/<database>-<UTC timestamp>.sql.gz`, with the table in the name
     * for a single-table dump.
     */
    private function destinationPath(string $database, ?string $table): string
    {
        $name = $table === null ? $database : $database.'.'.$table;

        return rtrim($this->project->homeDirPath(), '/')
            .'/'.self::DIRECTORY.'/'.$name.'-'.gmdate('Ymd\THis\Z').self::SUFFIX;
    }

    private function dump(string $database, ?string $table, string $destination): DatabaseExportResult
    {
        $staged = Exchange::file(self::STAGE_PREFIX);

        try {
            $this->mysql->dumpToGzip($database, $staged, $table);
            clearstatcache(true, $staged);

            $result = new DatabaseExportResult(
                $destination,
                (int) filesize($staged),
                (string) hash_file('sha256', $staged),
            );
            $this->prepareExportsDirectory(dirname($destination));
            $this->project->fileManager()->putFile($staged, $destination, self::FILE_MODE);

            return $result;
        } finally {
            @unlink($staged);
        }
    }

    /**
     * The top of the home is root's, so the account cannot create the directory
     * itself: the engine creates it once and hands it to the account, which
     * keeps it closed to everyone else.
     */
    private function prepareExportsDirectory(string $directory): void
    {
        $this->project->system()->filesystem()->makeDirWithParents(
            $directory,
            implode(':', $this->project->model()->linuxIds()),
        );
        $this->project->fileManager()->chmod($directory, self::DIRECTORY_MODE);
    }
}
