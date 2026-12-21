<?php

namespace App\System\Project\Backup;

use App\Lib\Limits\ResourceLimit;
use App\Models\MysqlDatabase;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Log;

/** The account's databases on the shared MariaDB, dumped and restored as gzipped SQL. */
class ProjectDatabases implements DumpedDatabases
{
    public function __construct(
        private UserProject $project,
        private JobDeadline $deadline,
    ) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $model = $this->project->model();
        $model->loadMissing('mysqlDatabases');

        /** @var list<string> $names */
        $names = $model->mysqlDatabases
            ->pluck('database')
            ->values()
            ->all();

        return $names;
    }

    public function dump(string $name, string $dest): void
    {
        $this->project->system()->mysql()->withTimeout($this->deadline->stepSeconds())->dumpToGzip($name, $dest);
    }

    /** Loaded as an account of the project's limited to $name, never as sites-db's root. */
    public function restore(string $name, string $sqlGzPath, ?int $timeout = null): void
    {
        $this->project->system()->mysql()->withTimeout($timeout ?? $this->deadline->stepSeconds())
            ->restoreFromGzip($this->project->model(), $name, $sqlGzPath);
    }

    public function restoreCopy(string $sourceName, string $name, string $sqlGzPath): void
    {
        $this->project->system()->mysql()->withTimeout($this->deadline->stepSeconds())
            ->restoreCopyFromGzip($this->project->model(), $sourceName, $name, $sqlGzPath);
    }

    public function size(string $name): int
    {
        return $this->project->system()->mysql()->databases()->getDatabaseSize($name);
    }

    public function exists(string $name): bool
    {
        return $this->project->system()->mysql()->databases()->databaseExists($name);
    }

    public function hasRow(string $name): bool
    {
        $model = $this->project->model();
        $model->loadMissing('mysqlDatabases');

        return $model->mysqlDatabases->contains('database', $name);
    }

    public function create(string $name): void
    {
        $this->project->system()->mysql()->databases()->createDatabase($name);
    }

    public function drop(string $name): void
    {
        $this->project->system()->mysql()->databases()->deleteDatabase($name);
    }

    /** A database dropped since the dump was taken is recreated, without grants, so its data can come back. */
    public function ensureRow(string $name): void
    {
        if ($this->hasRow($name)) {
            return;
        }

        $model = $this->project->model();
        RestoredDatabaseOwner::refuseUnlessTheProjects($model, $name, MysqlDatabase::class, Mysql::RESERVED_DATABASES);
        Log::warning('Restoring a database whose row no longer exists', [
            'username' => $this->project->username(),
            'database' => $name,
        ]);

        if (! $this->exists($name)) {
            $this->create($name);
        }
        MysqlDatabase::create(['user_id' => $model->id, 'database' => $name]);
    }

    /**
     * The name a database of the project has now that the engine renamed it from $name, or null. A restore in place writes
     * into it: the old name made again beside it took the data, and the project kept running on the renamed one.
     */
    public function renamedTo(string $name): ?string
    {
        /** @var MysqlDatabase $row */
        foreach ($this->project->model()->mysqlDatabases()->get() as $row) {
            $from = $row->getDetails()[MysqlDatabase::RENAMED_FROM] ?? [];
            if (is_array($from) && in_array($name, $from, true)) {
                return $row->database;
            }
        }

        return null;
    }

    /**
     * Making a database the project no longer has counts against its MySQL database limit, as a create does.
     *
     * @throws \RuntimeException when the project is at its limit
     */
    public function assertRoomFor(string $name): void
    {
        $model = $this->project->model();
        $limit = ResourceLimit::reached($model->getMysqlDatabasesLimit(), $model->mysqlDatabases()->count());
        if ($limit !== null) {
            throw new \RuntimeException("The database {$name} in the backup is no longer the project's, and making it again "
                ."would take the project past its MySQL databases limit of {$limit}. Delete a database or raise the limit, "
                .'then restore again.');
        }
    }
}
