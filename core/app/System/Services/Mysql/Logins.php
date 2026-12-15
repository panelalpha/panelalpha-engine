<?php

namespace App\System\Services\Mysql;

use App\Models\User;
use App\System\Services\Mysql;

/**
 * Whether a project's MySQL users may sign in: not while the project is suspended. They connect to the database server
 * directly, past the web server and the API, so a suspended project's users kept reading and writing its databases.
 * Locking keeps their passwords and grants, so after the unsuspend the site and the app sign in as before.
 */
final class Logins
{
    public function __construct(
        private readonly User $project,
        private readonly Mysql $mysql,
    ) {}

    /**
     * Locks every MySQL user of the project while it is suspended, ending the sessions they already had, and unlocks
     * them otherwise. Repeating it changes nothing more.
     */
    public function apply(): void
    {
        $suspended = $this->project->isSuspended();
        /** @var list<string> $names */
        $names = $this->project->mysqlUsers()->pluck('user')->all();
        foreach ($names as $name) {
            $this->follow($name, $suspended);
        }
    }

    /**
     * A user made while the project is suspended is locked like the others: CREATE USER makes it unlocked. A rename
     * or a new password is locked again too, so the lock does not rest on the server carrying it over.
     */
    public function lockIfSuspended(string $name): void
    {
        if ($this->project->isSuspended()) {
            $this->follow($name, true);
        }
    }

    private function follow(string $name, bool $locked): void
    {
        $users = $this->mysql->users();
        $users->setLocked($name, $locked);
        if ($locked) {
            $users->killSessions($name);
        }
    }
}
