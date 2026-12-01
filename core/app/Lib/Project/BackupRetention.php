<?php

namespace App\Lib\Project;

use App\Jobs\DeleteBackup;
use App\Models\Backup as BackupRecord;
use App\Models\BackupSchedule;
use App\Models\Task;
use Illuminate\Support\Collection;

/**
 * Keeps a project's automatic backups bounded by its schedule's `keep_last`. Manual backups are never touched; a failed
 * scheduled backup is pruned once it is older than the newest kept completed one. A backup kept from a deleted project
 * has no project and no schedule, so none of this reaches it. A backup in a read-only store is never pruned.
 */
class BackupRetention
{
    /** @return list<BackupRecord> the backups past `keep_last` that stay, their store being read-only */
    public function prune(BackupRecord $record): array
    {
        $userId = $record->user_id;
        if (! $record->isScheduled() || $userId === null) {
            return [];
        }

        $schedule = BackupSchedule::query()->where('user_id', $userId)->first();
        if ($schedule === null) {
            return [];
        }

        $keep = max(1, (int) $schedule->keep_last);
        $completed = $this->scheduledWithStatus($userId, 'completed');
        $kept = $completed->take($keep)->last();

        $failed = $this->scheduledWithStatus($userId, 'failed')
            ->filter(fn (BackupRecord $backup): bool => $kept !== null
                && $backup->created_at !== null
                && $backup->created_at->lt($kept->created_at));

        $skipped = [];
        foreach ($completed->slice($keep)->concat($failed) as $backup) {
            if ($backup->container?->read_only === true) {
                $skipped[] = $backup;

                continue;
            }
            $this->delete($backup);
        }

        return $skipped;
    }

    /**
     * @return Collection<int, BackupRecord>
     */
    private function scheduledWithStatus(int $userId, string $status): Collection
    {
        return BackupRecord::query()
            ->where('user_id', $userId)
            ->where('kind', 'scheduled')
            ->with('container')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (BackupRecord $backup): bool => $backup->backupStatus() === $status)
            ->values();
    }

    private function delete(BackupRecord $backup): void
    {
        $backup->setDeleteStatus('pending');
        $backup->error = null;
        $backup->save();

        $task = Task::start(
            jobType: DeleteBackup::class,
            queue: 'default',
            username: $backup->username,
            details: ['backup_id' => $backup->id, 'action' => 'delete'],
        );
        $backup->recordTask('delete', $task);
        DeleteBackup::dispatch($backup->id)->attachTask($task);
    }
}
