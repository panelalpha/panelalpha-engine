<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Backup\ContainerRemoval;
use App\Lib\Backup\StoredBackupRemoval;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class DeleteBackupContainer implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct(public int $containerId)
    {
        $this->onQueue('default');
    }

    /**
     * @throws \Exception
     */
    public function handle(): void
    {
        $this->runTask(function (): void {
            $container = BackupContainer::query()->find($this->containerId);
            if ($container === null) {
                return;
            }

            $inUse = ContainerRemoval::backupsInUse($container);
            if ($inUse !== []) {
                throw new RuntimeException(ContainerRemoval::inUseRefusal($inUse));
            }
            ContainerRemoval::assertBackupsDeletable($container, $container->backups()->count());
            foreach ($container->backups()->with('container')->get() as $backup) {
                $this->deleteBackup($backup);
            }

            $container->refresh();
            if ($container->backups()->exists()) {
                throw new RuntimeException('Cannot delete backup container while backups exist');
            }

            $container->deleteWithEmptyLocation();
        });
    }

    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Delete backup container job failed'));
        }
    }

    /** A kept backup of a deleted project goes like any other: the store is what it needs, not the project. */
    private function deleteBackup(BackupRecord $backup): void
    {
        (new StoredBackupRemoval)->removeOrFail($backup);
    }
}
