<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\KeptBackupSource;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class RestoreBackupInto implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct(
        public int $backupId,
        public string $targetUsername,
    ) {
        $this->onQueue('default');
    }

    /**
     * @throws \Exception
     */
    public function handle(): void
    {
        $this->runTask(function (): void {
            $record = BackupRecord::query()->find($this->backupId);
            if ($record === null) {
                throw new RuntimeException('The backup no longer exists.');
            }

            $source = $record->user_id === null ? null : User::query()->find($record->user_id);
            if ($record->user_id !== null && $source === null) {
                throw new RuntimeException('Backup user not found');
            }

            $target = User::findByUsername($this->targetUsername);
            if ($target === null) {
                throw new RuntimeException("Project '{$this->targetUsername}' no longer exists.");
            }

            $this->restore(app(ProjectRestore::class), $source, $record, $target);
        });
    }

    /** A backup no project owns any more was kept from a deleted one, and is restored from what it recorded of it. */
    private function restore(ProjectRestore $restore, ?User $source, BackupRecord $record, User $target): void
    {
        if ($source === null) {
            $restore->restoreFrom(KeptBackupSource::of($record), $record, $target, $this->taskLog(...));

            return;
        }

        $restore->restore($source, $record, $target, $this->taskLog(...));
    }

    private function taskLog(string $line): void
    {
        $this->logTaskStep($line);
    }

    /**
     * The task was cancelled before a worker took it: the new project is left as a failed restore leaves it, there to
     * inspect or delete with the reason in its error, not `pending` for good.
     */
    protected function cancelledBeforeWork(): void
    {
        $target = User::findByUsername($this->targetUsername);
        if ($target === null || in_array($target->asyncStatus()['restore'] ?? null, ['completed', 'failed'], true)) {
            return;
        }

        app(ProjectRestore::class)->markFailed($target, 'The restore was cancelled before it started; nothing was restored.');
    }

    public function failed(?Throwable $e): void
    {
        $target = User::findByUsername($this->targetUsername);
        if ($target === null || in_array($target->asyncStatus()['restore'] ?? null, ['completed', 'failed'], true)) {
            return;
        }

        // Not only the restore flag: a project left `pending` would read as one still being created.
        app(ProjectRestore::class)->markFailed($target, $e?->getMessage() ?? 'Restore job failed');
    }
}
