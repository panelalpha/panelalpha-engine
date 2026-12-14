<?php

namespace App\Jobs;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\DeployAlreadyRunningException;
use App\Jobs\Concerns\AttachTask;
use App\Lib\Project\BackupRetention;
use App\Lib\Task\TaskStep;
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

class CreateBackup implements ShouldQueue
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
                throw new RuntimeException('The backup no longer exists.');
            }

            $this->runBackup($this->ownerOf($record), $record);

            $record->refresh();
            if ($record->backupStatus() === 'failed') {
                throw new RuntimeException($record->error ?? 'Backup failed');
            }
            $record->load('items');
            $this->logTaskStep('Backup completed: '.$record->items->count().' item(s), '.TaskStep::bytes((int) $record->items->sum('size_bytes')));

            foreach (app(BackupRetention::class)->prune($record) as $kept) {
                $this->logTaskStep("Retention kept backup {$kept->id}: backup container '{$kept->container?->name}' is read-only.", 'warning');
            }
        });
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
     * A deploy, backup or restore already holding the lock, or a store that is read-only by now, fails the row too,
     * or a poller would see it stay `pending`.
     */
    private function runBackup(User $user, BackupRecord $record): void
    {
        try {
            $this->logTaskStep("Backup {$record->id} of '{$user->username}' started");
            $backup = $user->project()->backup($record)->reportingSteps(fn (string $line) => $this->logTaskStep($line));
            $backup->run();
            if ($backup->warnings() !== []) {
                $this->task()?->mergeDetails(['warnings' => $backup->warnings()]);
            }
        } catch (DeployAlreadyRunningException|BackupContainerReadOnlyException $e) {
            $this->recordFailure($record, $e->getMessage());

            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function recordFailure(BackupRecord $record, string $error): void
    {
        $record->setBackupStatus('failed');
        $record->error = $error;
        $record->save();
    }

    /**
     * The task was cancelled before a worker took it: the backup never began and is failed with that reason, or it
     * would stay `pending` for good, shown as a backup still being made.
     */
    protected function cancelledBeforeWork(): void
    {
        $record = BackupRecord::query()->find($this->backupId);
        if ($record !== null && ! in_array($record->backupStatus(), ['completed', 'failed'], true)) {
            $this->recordFailure($record, 'The backup was cancelled before it started.');
        }
    }

    /**
     * A run that died with its worker (the task reconciler calls failed() for it) left what it had uploaded: that goes
     * here, as run() removes a failed backup's, or the failed row keeps its partial objects and their size.
     */
    private function failUnfinished(BackupRecord $record, string $error): void
    {
        $user = User::query()->find($record->user_id);
        if ($user === null) {
            $this->recordFailure($record, $error);

            return;
        }

        try {
            $user->project()->backup($record)->failInterrupted($error);
        } catch (Throwable $cleanup) {
            $this->recordFailure($record, $error.'; cleanup failed: '.$cleanup->getMessage());
        }
    }

    public function failed(?Throwable $e): void
    {
        $record = BackupRecord::query()->find($this->backupId);
        if ($record !== null && ! in_array($record->backupStatus(), ['completed', 'failed'], true)) {
            $this->failUnfinished($record, $e?->getMessage() ?? 'Backup job failed');
        }

        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Backup job failed'));
        }
    }
}
