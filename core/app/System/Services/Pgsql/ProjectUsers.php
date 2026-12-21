<?php

namespace App\System\Services\Pgsql;

use App\Lib\Limits\CreateLock;
use App\Lib\Project\ProjectDeleter;
use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System;
use App\System\Services\Mysql\RenamedNames;
use Illuminate\Validation\ValidationException;

/**
 * A project's PostgreSQL users as the API manages them, and what each may do
 * in the project's databases: a role on the shared server and a row of the
 * project, under its prefix.
 */
class ProjectUsers
{
    /** @var list<string> */
    private const RESERVED_NAMES = ['postgres', 'public', 'root', 'admin', 'administrator'];

    public function __construct(
        private readonly System $system,
    ) {}

    /** @return list<PgsqlUser> each with the `databases` of the project it holds privileges on */
    public function withDatabases(User $user): array
    {
        $privileges = $this->system->pgsql()->privileges();
        $databases = $user->pgsqlDatabases->pluck('database')->all();
        $rows = [];
        foreach ($user->pgsqlUsers as $pgsqlUser) {
            $pgsqlUser->databases = array_keys($privileges->showPrivileges($pgsqlUser->user, $databases));
            $rows[] = $pgsqlUser;
        }

        return $rows;
    }

    /** $name gets the project's prefix when it lacks it. */
    public function create(User $user, string $name, string $password): PgsqlUser
    {
        /** @var PgsqlUser */
        return CreateLock::hold($user, 'pgsql_users', function () use ($user, $name, $password): PgsqlUser {
            ProjectDeleter::assertNotDeleting($user);
            $name = $user->qualifyPgsqlName($name);
            $this->refuseUnusableName($user, $name);

            $this->system->pgsql()->users()->createUser($name, $password);

            /** @var PgsqlUser */
            return PgsqlUser::create([
                'user_id' => $user->id,
                'user' => $name,
            ]);
        });
    }

    public function delete(User $user, PgsqlUser $row): void
    {
        $this->system->pgsql()->users()->deleteUser($row->user, $user->pgsqlDatabases->pluck('database')->all());
        $row->delete();
    }

    public function rename(User $user, PgsqlUser $row, string $name): void
    {
        $newName = $user->qualifyPgsqlName($name);
        $this->refuseUnusableName($user, $newName, $row->user);

        if ($newName !== $row->user) {
            $this->system->pgsql()->users()->renameUser($row->user, $newName);
            RenamedNames::rename($row, 'user', $newName);
        }
    }

    public function changePassword(PgsqlUser $row, string $password): void
    {
        $this->system->pgsql()->users()->changeUserPassword($row->user, $password);
        $row->touch();
    }

    /** `ALL PRIVILEGES`, a list such as `SELECT, INSERT`, or an empty string for nothing. */
    public function privilegesOn(PgsqlUser $row, PgsqlDatabase $db): string
    {
        $held = $this->system->pgsql()->privileges()->showPrivileges($row->user, [$db->database]);

        return $held[$db->database] ?? '';
    }

    public function setPrivileges(PgsqlUser $row, PgsqlDatabase $db, string $privileges): void
    {
        $this->system->pgsql()->privileges()->updatePrivileges($row->user, $db->database, $privileges);
        $row->touch();
    }

    public function revokePrivileges(PgsqlUser $row, PgsqlDatabase $db): void
    {
        $this->system->pgsql()->privileges()->revokeIfExists($row->user, $db->database);
        $row->touch();
    }

    /**
     * 422 for a prefixed name PostgreSQL reserves, cannot hold, or that is
     * taken on the server: roles are shared by every project on it.
     * `$current` is the user being renamed, which may keep its name.
     */
    private function refuseUnusableName(User $user, string $name, ?string $current = null): void
    {
        $lower = strtolower($name);
        if (in_array($lower, self::RESERVED_NAMES, true) || str_starts_with($lower, 'pg_')) {
            throw ValidationException::withMessages([
                'name' => 'This username is reserved by PostgreSQL and cannot be used.',
            ]);
        }

        if (strlen($name) > NameLimits::USER) {
            throw ValidationException::withMessages([
                'name' => 'PostgreSQL user name with prefix exceeds '.NameLimits::USER.' characters (PostgreSQL limit). Current length: '.strlen($name).' characters.',
            ]);
        }

        if ($name === $current) {
            return;
        }

        if ($user->pgsqlUsers()->getQuery()->where('user', $name)->exists()
            || $this->system->pgsql()->users()->userExists($name)) {
            throw ValidationException::withMessages([
                'name' => 'User with given name already exists.',
            ]);
        }
    }
}
