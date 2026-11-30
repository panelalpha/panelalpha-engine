<?php

namespace App\Console\Commands\Backup\Kept;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Backup\StoredBackupRemoval;
use Illuminate\Console\Command;

class DeleteCommand extends Command
{
    use ConfirmsChanges;
    use KeptBackupLookup;

    protected $signature = 'backup:kept:delete
        {backup : Kept backup id}
        {--force : Skip confirmation}';

    protected $description = 'Delete a backup kept from a deleted project, in-process';

    public function handle(): int
    {
        $backup = $this->keptOrFail((string) $this->argument('backup'));

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }

        if (! $this->option('force') && ! $this->confirm("Delete backup {$backup->id} of the deleted project '{$backup->username}'? It cannot be restored afterwards.")) {
            $this->info('Cancelled.');

            return 0;
        }

        try {
            (new StoredBackupRemoval)->removeOrFail($backup);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info("Backup {$backup->id} deleted.");

        return 0;
    }
}
