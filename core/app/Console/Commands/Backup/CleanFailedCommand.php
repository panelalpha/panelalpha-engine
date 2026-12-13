<?php

namespace App\Console\Commands\Backup;

use App\Lib\Backup\FailedBackupCleanup;
use Illuminate\Console\Command;

/**
 * Removes what failed backups left in their store when their own cleanup could not, such as a store that was down.
 * Hourly, from the scheduler. One in a read-only store stays marked and is named as skipped; one whose store still
 * refuses stays marked for the next run.
 */
class CleanFailedCommand extends Command
{
    protected $signature = 'backup:failed:clean';

    protected $description = 'Remove what failed backups left in their store when their own cleanup could not';

    public function handle(FailedBackupCleanup $cleanup): int
    {
        $cleaned = 0;
        $failed = 0;
        $skipped = 0;
        foreach (FailedBackupCleanup::due()->with('container')->get() as $backup) {
            if ($backup->container?->read_only === true) {
                $this->line("Skipped failed backup {$backup->id} of '{$backup->username}': backup container '{$backup->container->name}' is read-only.");
                $skipped++;

                continue;
            }
            try {
                $cleanup->clean($backup);
            } catch (\Throwable $e) {
                $this->error("Failed backup {$backup->id} of '{$backup->username}': ".$e->getMessage());
                $failed++;

                continue;
            }
            $this->line("Removed what failed backup {$backup->id} of '{$backup->username}' left in its store.");
            $cleaned++;
        }

        $this->info("Cleaned {$cleaned} failed backup(s)"
            .($skipped > 0 ? ", {$skipped} skipped in a read-only container" : '')
            .($failed > 0 ? ", {$failed} still refused by their store." : '.'));

        return $failed > 0 ? 1 : 0;
    }
}
