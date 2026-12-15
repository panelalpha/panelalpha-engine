<?php

namespace App\Jobs;

use App\Exceptions\DeployAlreadyRunningException;
use App\Jobs\Concerns\AttachTask;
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

class RestoreBackup implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /**
     * @param  array<string, mixed>  $only
     * @param  array<string, mixed>  $exclude
     */
    public function __construct(
        public int $backupId,
        public array $only = [],
        public array $exclude = [],
        public bool $deleteExistingFiles = true,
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

            $this->runRestore($this->ownerOf($record), $record);

            $record->refresh();
            if ($record->restoreStatus() === 'failed') {
                throw new RuntimeException($record->error ?? 'Restore failed');
            }
            $this->logTaskStep('Restore completed');
        });
    }

    /** The task was cancelled before a worker took it: nothing was restored, and the restore stays `pending` no more. */
    protected function cancelledBeforeWork(): void
    {
        $record = BackupRecord::query()->find($this->backupId);
        if ($record !== null && ! in_array($record->restoreStatus(), ['completed', 'failed'], true)) {
            $this->recordFailure($record, 'The restore was cancelled before it started; nothing was restored.');
        }
    }

    public function failed(?Throwable $e): void
    {
        $record = BackupRecord::query()->find($this->backupId);
        if ($record !== null && ! in_array($record->restoreStatus(), ['completed', 'failed'], true)) {
            $this->failUnfinished($record, $e?->getMessage() ?? 'Restore job failed');
        }

        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Restore job failed'));
        }
    }

    /**
     * A run that died with its worker (the task reconciler calls failed() for it) left what it had set aside and, on a
     * container project, the app stopped: both are settled here, as the run's own rollback would have.
     */
    private function failUnfinished(BackupRecord $record, string $error): void
    {
        $user = User::query()->find($record->user_id);
        if ($user === null) {
            $this->recordFailure($record, $error);

            return;
        }

        try {
            $user->project()->backup($record)->failInterruptedRestore($error);
        } catch (Throwable $settle) {
            $this->recordFailure($record, $error.'; '.$settle->getMessage());
        }
    }

    private function ownerOf(BackupRecord $record): User
    {
        $user = User::query()->find($record->user_id);
        if ($user === null) {
            $this->recordFailure($record, 'Backup user not found');
            throw new RuntimeException('Backup user not found');
        }

        return $user;
    }

    /**
     * A deploy, backup or restore already holding the lock fails the row too,
     * or a poller would see it stay `pending`.
     */
    private function runRestore(User $user, BackupRecord $record): void
    {
        try {
            $this->logTaskStep("Restore of backup {$record->id} into '{$user->username}' started"
                .($this->deleteExistingFiles ? '' : ', keeping the files there now'));
            $skipped = $user->project()->backup($record)
                ->reportingSteps(fn (string $line) => $this->logTaskStep($line))
                ->restore($this->only, $this->exclude, $this->deleteExistingFiles);
            foreach ($skipped as $path) {
                $this->logTaskStep("Left {$path} as it was: the account does not own it, so its files were not restored.", 'warning');
            }
        } catch (DeployAlreadyRunningException $e) {
            $this->recordFailure($record, $e->getMessage());

            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function recordFailure(BackupRecord $record, string $error): void
    {
        $record->setRestoreStatus('failed');
        $record->error = $error;
        $record->save();
    }
}
