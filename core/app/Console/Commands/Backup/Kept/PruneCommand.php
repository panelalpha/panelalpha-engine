<?php

namespace App\Console\Commands\Backup\Kept;

use App\Lib\Backup\KeptBackupRetention;
use App\Lib\Backup\StoredBackupRemoval;
use App\Models\Backup as BackupRecord;
use Illuminate\Console\Command;

/**
 * Deletes the kept backups past the retention (`deleted_project_backup_days`), counted from their project's delete,
 * so a changed retention applies to those kept before it too. Daily, from the scheduler.
 */
class PruneCommand extends Command
{
    protected $signature = 'backup:kept:prune';

    protected $description = 'Delete the backups kept from deleted projects that are past the retention';

    public function handle(): int
    {
        $days = KeptBackupRetention::days();
        if ($days === 0) {
            $this->info('Kept backups stay until they are deleted (deleted_project_backup_days is 0).');

            return 0;
        }

        $failed = 0;
        $deleted = 0;
        foreach (KeptBackupRetention::due()->with(['container', 'items'])->get() as $backup) {
            if ($this->remove($backup)) {
                $deleted++;
            } else {
                $failed++;
            }
        }

        $this->info("Deleted {$deleted} kept backup(s) older than {$days} day(s)".($failed > 0 ? ", {$failed} failed." : '.'));

        return $failed > 0 ? 1 : 0;
    }

    /** One store that refuses does not keep the rest: its backup stays, marked failed, for the next run. */
    private function remove(BackupRecord $backup): bool
    {
        try {
            (new StoredBackupRemoval)->removeOrFail($backup);
        } catch (\Throwable $e) {
            $this->error("Backup {$backup->id} of '{$backup->username}': ".$e->getMessage());

            return false;
        }

        $this->line("Deleted backup {$backup->id} of '{$backup->username}'.");

        return true;
    }
}
