<?php

namespace App\System\Services\Pgsql;

use App\Exceptions\NotFoundException;
use App\Exceptions\ProblemException;
use App\Jobs\RenamePgsqlDatabase;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\ProjectIdle;
use App\Models\PgsqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Projects;
use App\System\Services\Mysql\RenamedNames;

/**
 * A project's PostgreSQL databases as the API manages them: each one held on
 * the shared server and recorded as a row of the project, under its prefix.
 */
class ProjectDatabases
{
    /** @var list<string> */
    public const RESERVED_NAMES = ['postgres', 'template0', 'template1'];

    public function __construct(
        private readonly System $system,
    ) {}

    /** @return list<PgsqlDatabase> each with its `size_bytes` */
    public function withSizes(User $user): array
    {
        $databases = $this->system->pgsql()->databases();
        $rows = [];
        foreach ($user->pgsqlDatabases as $db) {
            $db->size_bytes = $databases->getDatabaseSize($db->database);
            $rows[] = $db;
        }

        return $rows;
    }

    /**
     * $name gets the project's prefix when it lacks it.
     *
     * @throws DatabasesLimitReached
     */
    public function create(User $user, string $name): PgsqlDatabase
    {
        $this->refuseOverLimit($user);
        $dbname = $user->qualifyPgsqlName($name);
        $this->refuseUnusableName($user, $dbname);

        $this->system->pgsql()->databases()->createDatabase($dbname);

        /** @var PgsqlDatabase */
        return PgsqlDatabase::create([
            'user_id' => $user->id,
            'database' => $dbname,
        ]);
    }

    public function delete(PgsqlDatabase $db): void
    {
        $this->system->pgsql()->databases()->deleteDatabase($db->database);
        $db->delete();
    }

    /** The rename as a task of the project, which {@see renameByName()} carries out. */
    public function queueRename(User $user, PgsqlDatabase $db, string $name): Task
    {
        Projects::assertNoPushInPair($user);
        ProjectIdle::assert($user);
        $newName = $user->qualifyPgsqlName($name);
        $this->refuseUnusableName($user, $newName);

        $task = Task::start(
            jobType: RenamePgsqlDatabase::class,
            queue: 'default',
            username: $user->username,
            details: [
                'action' => 'pgsql_database_rename',
                'from' => $db->database,
                'to' => $newName,
            ],
        );
        RenamePgsqlDatabase::dispatch($user->username, $db->database, $newName)->attachTask($task);

        return $task;
    }

    public function renameByName(string $username, string $from, string $to): void
    {
        $user = User::findByUsername($username)
            ?? throw new NotFoundException("Project '{$username}' not found.", User::class);
        /** @var ?PgsqlDatabase $database */
        $database = $user->pgsqlDatabases()->getQuery()->where('database', $from)->first();
        if ($database === null) {
            throw new NotFoundException("PostgreSQL database '{$from}' not found.", PgsqlDatabase::class);
        }

        $this->rename($database, $to);
    }

    private function rename(PgsqlDatabase $database, string $to): void
    {
        $databases = $this->system->pgsql()->databases();
        if ($databases->databaseExists($to)) {
            throw new \RuntimeException("Database '{$to}' already exists");
        }
        $databases->renameDatabase($database->database, $to);
        RenamedNames::rename($database, 'database', $to);
    }

    private function refuseOverLimit(User $user): void
    {
        $limit = $user->getPgsqlDatabasesLimit();
        if ($limit !== null && ! ResourceLimit::isUnlimited($limit) && $limit <= $user->pgsqlDatabases()->count()) {
            throw new DatabasesLimitReached($limit);
        }
    }

    /** 422 for a prefixed name PostgreSQL reserves, cannot hold, or another database of the project already uses. */
    private function refuseUnusableName(User $user, string $name): void
    {
        if (in_array(strtolower($name), self::RESERVED_NAMES, true) || str_starts_with(strtolower($name), 'pg_')) {
            throw ProblemException::one('name', 'reserved_name', 'This database name is reserved by PostgreSQL and cannot be used.');
        }

        if (strlen($name) > NameLimits::DATABASE) {
            throw ProblemException::one(
                'name',
                'name_too_long',
                'Database name with prefix exceeds '.NameLimits::DATABASE.' characters (PostgreSQL limit). Current length: '.strlen($name).' characters.'
            );
        }

        if ($user->pgsqlDatabases()->getQuery()->where('database', $name)->exists()) {
            throw ProblemException::one('name', 'name_taken', 'Database with given name already exists.');
        }

        if ($this->system->pgsql()->databases()->databaseExists($name)) {
            throw ProblemException::one('name', 'name_taken', 'A database with this name already exists on the server.');
        }
    }
}
