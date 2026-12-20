<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Jobs\RenameMysqlDatabase;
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
        return self::holding($user, static function () use ($user, $queue): Task {
            self::assert($user);

            return $queue();
        });
    }

    /**
     * $change run holding the lock queue() takes, so no job of the project is queued while it runs: a database delete
     * whose check passed just before an import or rename was queued answered 200, and that task then failed.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws ProjectBusyException
     */
    public static function holding(User $user, callable $change): mixed
    {
        $wait = (int) config('projects.queue_lock_wait_seconds', self::LOCK_WAIT_SECONDS);
        try {
            return Cache::lock(self::lockKey($user), self::LOCK_SECONDS)->block($wait, $change);
        } catch (LockTimeoutException) {
            throw ProjectBusyException::queueing($user->username);
        }
    }

    /**
     * Refuses while a rename of one of the project's MySQL databases is queued or running: it moves every grant on the
     * database by the names it read when it started, so a grant saved or a user renamed meanwhile was lost or left on
     * the old name. Checked holding {@see holding()}, as the rename is queued holding it.
     *
     * @throws ProjectBusyException
     */
    public static function assertNoMysqlRename(User $user): void
    {
        $rename = Task::query()
            ->where('username', $user->username)
            ->where('job_type', RenameMysqlDatabase::class)
            ->whereIn('status', [Task::STATUS_QUEUED, Task::STATUS_RUNNING])
            ->orderBy('id')
            ->first();
        if ($rename !== null) {
            throw ProjectBusyException::taskRunning($user->username, $rename);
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
