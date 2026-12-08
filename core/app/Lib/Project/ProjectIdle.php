<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Task;
use App\Models\User;

/** The 409 a database rename answers before it queues, for MySQL and PostgreSQL alike. */
final class ProjectIdle
{
    /**
     * Refuses while another job of the project is queued or running, or a deploy holds the account lock.
     *
     * @throws ProjectBusyException
     */
    public static function assert(User $user): void
    {
        $busy = Task::query()
            ->where('username', $user->username)
            ->whereIn('status', [Task::STATUS_QUEUED, Task::STATUS_RUNNING])
            ->orderBy('id')
            ->first();
        if ($busy !== null) {
            throw ProjectBusyException::taskRunning($user->username, $busy);
        }

        if (DeployLogger::isLockedFor($user->username)) {
            throw ProjectBusyException::lockHeld($user->username);
        }
    }
}
