<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Backup\StoredBackupRemoval;
use App\Models\Backup as BackupRecord;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/** Deletes one backup, of a project or kept from a deleted one ({@see StoredBackupRemoval}). */
class DeleteBackup implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct(public int $backupId)
    {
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
                $this->logTaskStep("Backup {$this->backupId} is already gone: nothing to delete");

                return;
            }

            $this->logTaskStep("Deleting backup {$record->id}".self::whereFrom($record));
            (new StoredBackupRemoval)->removeOrFail($record);
            $this->logTaskStep("Backup {$record->id} deleted");
        });
    }

    /** The task was cancelled before a worker took it: the backup is still there, and its delete stays `pending` no more. */
    protected function cancelledBeforeWork(): void
    {
        $record = BackupRecord::query()->find($this->backupId);
        if ($record !== null && ! in_array($record->deleteStatus(), ['completed', 'failed'], true)) {
            $this->recordFailure($record, 'The delete was cancelled before it started; the backup was kept.');
        }
    }

    public function failed(?Throwable $e): void
    {
        $record = BackupRecord::query()->find($this->backupId);
        if ($record !== null && ! in_array($record->deleteStatus(), ['completed', 'failed'], true)) {
            $this->recordFailure($record, $e?->getMessage() ?? 'Delete job failed');
        }

        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Delete job failed'));
        }
    }

    /** Where the backup lies, as the task log names it: its container, when it has one. */
    private static function whereFrom(BackupRecord $record): string
    {
        $container = $record->container?->name;

        return $container !== null && $container !== '' ? " from backup container '{$container}'" : '';
    }

    private function recordFailure(BackupRecord $record, string $error): void
    {
        $record->setDeleteStatus('failed');
        $record->error = $error;
        $record->save();
    }
}
