<?php

namespace App\Lib\Backup;

use App\Exceptions\ProblemException;
use App\Jobs\RestoreBackupInto;
use App\Models\Backup as BackupRecord;
use App\Models\Task;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a delete of a backup from running beside a restore-into reading it, and the other way round, for a project's
 * own backups and kept ones alike.
 *
 * Both record their use under one lock per backup. A restore-into creates its new project before its task exists, so
 * it reserves the backup under the lock and keeps the reservation until its task is queued.
 */
final class BackupUse
{
    private const string LOCK = 'backup-delete:';

    private const int LOCK_SECONDS = 10;

    private const string STARTING = 'backup-restore-into-starting:';

    /** A reservation a dead request left behind stops holding the backup after this long. */
    private const int STARTING_SECONDS = 900;

    public const string RESTORING = 'backup_restoring';

    public const string DELETING = 'backup_deleting';

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function locked(int $backupId, callable $work): mixed
    {
        return Cache::lock(self::LOCK.$backupId, self::LOCK_SECONDS)->block(self::LOCK_SECONDS, $work);
    }

    /** Whether a restore-into of this backup is queued, running or being started. */
    public static function isRestoredInto(BackupRecord $backup): bool
    {
        if (self::isReservedForRestoreInto($backup->id)) {
            return true;
        }

        return Task::query()
            ->where('job_type', RestoreBackupInto::class)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->get()
            ->contains(static fn (Task $task): bool => (int) ($task->details['backup_id'] ?? 0) === $backup->id);
    }

    /** Whether a restore-into of this backup has reserved it and is still creating its project, before its task exists. */
    public static function isReservedForRestoreInto(int $backupId): bool
    {
        return (int) Cache::get(self::STARTING.$backupId, 0) > 0;
    }

    /** Whether the backup's last delete task is still queued or running. */
    public static function isBeingDeleted(BackupRecord $backup): bool
    {
        $taskId = ($backup->async_status ?? [])['delete_task_id'] ?? null;
        $task = is_int($taskId) ? Task::query()->find($taskId) : null;

        return $task !== null && ! $task->isTerminal();
    }

    /**
     * Queues a restore-into of the backup unless it is being deleted. $queue runs outside the lock: it creates the new
     * project, which takes longer than the lock lasts.
     *
     * @param  callable(): Task  $queue
     *
     * @throws ProblemException 409 `backup_deleting`
     */
    public static function restoringInto(BackupRecord $backup, callable $queue): Task
    {
        self::locked($backup->id, function () use ($backup): void {
            $fresh = $backup->fresh() ?? $backup;
            if (self::isBeingDeleted($fresh)) {
                throw ProblemException::conflict('backup', self::DELETING, 'This backup is being deleted, so it cannot be restored.');
            }
            self::reserve($backup->id, 1);
        });

        try {
            return $queue();
        } finally {
            self::locked($backup->id, static fn () => self::reserve($backup->id, -1));
        }
    }

    private static function reserve(int $backupId, int $by): void
    {
        $count = max(0, (int) Cache::get(self::STARTING.$backupId, 0) + $by);
        if ($count === 0) {
            Cache::forget(self::STARTING.$backupId);

            return;
        }
        Cache::put(self::STARTING.$backupId, $count, self::STARTING_SECONDS);
    }
}
