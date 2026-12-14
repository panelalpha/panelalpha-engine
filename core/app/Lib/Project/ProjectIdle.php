<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Task;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/** The 409 a database rename answers before it queues, for MySQL and PostgreSQL alike. */
final class ProjectIdle
{
    /** How long the lock lives if its holder dies; far longer than a check and a queued task take. */
    private const int LOCK_SECONDS = 30;

    /** How long a request waits for another of the project to queue its job; tests shorten it. */
    private const int LOCK_WAIT_SECONDS = 10;

    /**
     * assert() and the queueing of the job it guards in one step: two exports sent together both passed the check
     * before either had queued, and the second task failed on the lock the first one held.
     *
     * @template T of Task
     *
     * @param  callable(): T  $queue
     * @return T
     *
     * @throws ProjectBusyException
     */
    public static function queue(User $user, callable $queue): Task
    {
        $wait = (int) config('projects.queue_lock_wait_seconds', self::LOCK_WAIT_SECONDS);
        try {
            return Cache::lock(self::lockKey($user), self::LOCK_SECONDS)->block($wait, function () use ($user, $queue): Task {
                self::assert($user);

                return $queue();
            });
        } catch (LockTimeoutException) {
            throw ProjectBusyException::queueing($user->username);
        }
    }

    public static function lockKey(User $user): string
    {
        return "project-job-queue:{$user->id}";
    }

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
