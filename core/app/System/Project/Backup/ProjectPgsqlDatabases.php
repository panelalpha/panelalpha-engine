<?php

namespace App\System\Project\Backup;

use App\Models\PgsqlDatabase;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use App\System\Services\Pgsql;
use Illuminate\Support\Facades\Log;

/** The account's databases on the shared PostgreSQL server, dumped and restored as gzipped SQL. */
class ProjectPgsqlDatabases implements DumpedDatabases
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
        $model->loadMissing('pgsqlDatabases');

        /** @var list<string> $names */
        $names = $model->pgsqlDatabases
            ->pluck('database')
            ->values()
            ->all();

        return $names;
    }

    public function dump(string $name, string $dest): void
    {
        $this->pgsql($this->deadline->stepSeconds())->dumpToGzip($name, $dest);
    }

    /** The project's users get back on the restored database what they held on it before. */
    public function restore(string $name, string $sqlGzPath, ?int $timeout = null): void
    {
        $model = $this->project->model();
        $model->loadMissing('pgsqlUsers');

        /** @var list<string> $users */
        $users = $model->pgsqlUsers->pluck('user')->values()->all();
        $this->pgsql($timeout ?? $this->deadline->stepSeconds())->replaceFromGzip($name, $sqlGzPath, $users);
    }

    public function exists(string $name): bool
    {
        return $this->project->system()->pgsql()->databases()->databaseExists($name);
    }

    public function create(string $name): void
    {
        $this->project->system()->pgsql()->databases()->createDatabase($name);
    }

    public function drop(string $name): void
    {
        $this->project->system()->pgsql()->databases()->deleteDatabase($name);
    }

    public function hasRow(string $name): bool
    {
        $model = $this->project->model();
        $model->loadMissing('pgsqlDatabases');

        return $model->pgsqlDatabases->contains('database', $name);
    }

    /** A database dropped since the dump was taken is recreated, without grants, so its data can come back. */
    public function ensureRow(string $name): void
    {
        if ($this->hasRow($name)) {
            return;
        }

        $model = $this->project->model();
        RestoredDatabaseOwner::refuseUnlessTheProjects($model, $name, PgsqlDatabase::class, Pgsql\ProjectDatabases::RESERVED_NAMES);
        Log::warning('Restoring a PostgreSQL database whose row no longer exists', [
            'username' => $this->project->username(),
            'database' => $name,
        ]);

        $databases = $this->project->system()->pgsql()->databases();
        if (! $databases->databaseExists($name)) {
            $databases->createDatabase($name);
        }
        PgsqlDatabase::create(['user_id' => $model->id, 'database' => $name]);
        $model->unsetRelation('pgsqlDatabases');
    }

    private function pgsql(int $timeout): Pgsql
    {
        return $this->project->system()->pgsql()->withTimeout($timeout);
    }
}
