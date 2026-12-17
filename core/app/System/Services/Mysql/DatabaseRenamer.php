<?php

namespace App\System\Services\Mysql;

use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Log;

/**
 * Renames one MySQL database in place: its data, grants and row. The old one is dropped only after all of that
 * succeeded; a failure before the drop moves tables back, removes the new database and puts the grants back.
 */
class DatabaseRenamer
{
    public function __construct(
        private readonly Mysql $mysql,
        private readonly DatabaseCopier $copier,
    ) {}

    public function rename(User $user, MysqlDatabase $row, string $newName): void
    {
        $oldName = $row->database;
        $this->refuseExisting($newName);

        $grants = $this->grantsOn($user, $oldName);
        $moved = [];

        try {
            $moved = $this->copy($user, $oldName, $newName, array_keys($grants));
            $this->moveGrants($grants, $oldName, $newName);
        } catch (\Throwable $e) {
            throw $this->undo($grants, $oldName, $newName, $moved, $e);
        }

        $from = $row->getDetails()[MysqlDatabase::RENAMED_FROM] ?? [];
        $row->setDetails([MysqlDatabase::RENAMED_FROM => array_values(array_unique([...(is_array($from) ? $from : []), $oldName]))]);
        $row->database = $newName;
        $row->save();
        $this->mysql->databases()->deleteDatabase($oldName);
    }

    private function refuseExisting(string $name): void
    {
        if ($this->mysql->databases()->databaseExists($name)) {
            throw new \RuntimeException("Database '{$name}' already exists");
        }
    }

    /**
     * A database of only base tables moves by metadata alone, in one atomic statement. Anything else -- a view,
     * trigger, routine or event -- cannot, and is streamed over by a dump and an import as the database's own account.
     *
     * @param  list<string>  $users  the project's MySQL users granted on $from
     * @return list<string> the tables moved out of $from, none for a copy
     */
    private function copy(User $owner, string $from, string $to, array $users): array
    {
        if ($this->mysql->databases()->hasObjectsBeyondTables($from)) {
            $account = $this->mysql->importAccount($owner, $from);
            $this->closeToUsers($from, $users);
            $this->copier->copyDatabase($from, $to, $account);

            return [];
        }

        $this->mysql->databases()->createDatabase($to);
        $tables = $this->mysql->databases()->tables($from);
        if ($tables !== []) {
            $this->moveTablesWithinLockWait($from, $to, $tables);
        }

        return $tables;
    }

    /**
     * Bounded, a move behind another connection's lock fails having moved nothing and the rename is undone.
     *
     * @param  list<string>  $tables
     */
    private function moveTablesWithinLockWait(string $from, string $to, array $tables): void
    {
        $this->mysql->databases()->waitingForLocksAtMost(Databases::CLIENT_LOCK_WAIT_SECONDS)->renameTables($from, $to, $tables);
    }

    /**
     * A dump copies a snapshot, so the users lose the database and their open
     * sessions first: a write during the copy fails instead of being dropped.
     *
     * @param  list<string>  $users
     */
    private function closeToUsers(string $database, array $users): void
    {
        foreach ($users as $user) {
            $this->mysql->privileges()->revokeIfExists($user, $database);
            $this->mysql->users()->killSessions($user);
        }
    }

    /**
     * The phpMyAdmin account is among them: a grant it kept on the old name would apply to the next database created
     * under that name.
     *
     * @return array<string, string> MySQL user => privileges held on the database
     */
    private function grantsOn(User $user, string $database): array
    {
        $accounts = [];
        foreach ($user->mysqlUsers as $row) {
            $accounts[] = $row->user;
        }
        $accounts[] = SsoAccount::nameFor($user);

        $grants = [];
        foreach ($accounts as $account) {
            $privileges = $this->mysql->privileges()->showPrivileges($account)[$database] ?? null;
            if ($privileges !== null) {
                $grants[$account] = $privileges;
            }
        }

        return $grants;
    }

    /**
     * @param  array<string, string>  $grants
     */
    private function moveGrants(array $grants, string $from, string $to): void
    {
        foreach ($grants as $user => $privileges) {
            $this->mysql->privileges()->updatePrivileges($user, $to, $privileges);
            $this->mysql->privileges()->revokeIfExists($user, $from);
        }
    }

    /**
     * The new database is dropped only once it holds nothing of the old one: a copy, or tables already moved
     * back. Tables that cannot be moved back stay in it, and the failure says where they are.
     *
     * @param  array<string, string>  $grants
     * @param  list<string>  $moved
     */
    private function undo(array $grants, string $from, string $to, array $moved, \Throwable $cause): \Throwable
    {
        $movedBack = $this->moveBack($to, $from, $moved);
        if ($movedBack) {
            $this->dropIfPresent($to);
        }

        foreach ($grants as $user => $privileges) {
            $this->mysql->privileges()->revokeIfExists($user, $to);
            $this->mysql->privileges()->updatePrivileges($user, $from, $privileges);
        }

        if ($movedBack) {
            return $cause;
        }

        return new \RuntimeException(
            $cause->getMessage()." The tables could not be moved back to '{$from}' and are kept in '{$to}'.",
            0,
            $cause,
        );
    }

    /**
     * @param  list<string>  $tables
     */
    private function moveBack(string $from, string $to, array $tables): bool
    {
        if ($tables === []) {
            return true;
        }

        try {
            $this->mysql->databases()->renameTables($from, $to, $tables);
        } catch (\Throwable $e) {
            Log::warning("Database rename could not move the tables of '{$from}' back to '{$to}': ".$e->getMessage());

            return false;
        }

        return true;
    }

    private function dropIfPresent(string $name): void
    {
        try {
            $this->mysql->databases()->deleteDatabase($name);
        } catch (\Throwable $ignored) {
        }
    }
}
