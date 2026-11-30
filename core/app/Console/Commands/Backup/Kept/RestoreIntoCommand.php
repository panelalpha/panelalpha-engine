<?php

namespace App\Console\Commands\Backup\Kept;

use App\Console\Commands\Backup\RestoresIntoNewProject;
use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\KeptBackupSource;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use Illuminate\Console\Command;

class RestoreIntoCommand extends Command
{
    use ConfirmsChanges;
    use KeptBackupLookup;
    use RestoresIntoNewProject;

    protected $signature = 'backup:kept:restore-into
        {backup : Kept backup id}
        {--as= : The new project\'s account name}
        {--domain= : The new project\'s main domain}
        {--force : Skip confirmation}';

    protected $description = 'Restore a backup kept from a deleted project into a new project, in-process';

    /** The new project's limits, with the options `project:limit:set` takes. */
    public function __construct()
    {
        $this->signature .= self::limitOptions();

        parent::__construct();
    }

    public function handle(): int
    {
        $newUsername = trim((string) $this->option('as'));
        if ($newUsername === '') {
            $this->error('Pass the new project name with --as.');

            return 1;
        }

        $backup = $this->keptOrFail((string) $this->argument('backup'));

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }

        if (! $this->option('force') && ! $this->confirm("Restore backup {$backup->id} of the deleted project '{$backup->username}' into a new project '{$newUsername}'?")) {
            $this->info('Cancelled.');

            return 0;
        }

        return $this->reportRestore($backup, fn (): User => $this->restoreInto($backup, $newUsername));
    }

    private function restoreInto(BackupRecord $backup, string $newUsername): User
    {
        $source = KeptBackupSource::of($backup);

        return app(ProjectRestore::class)->restoreNowFrom($source, $backup, $this->newProjectInput($source, $newUsername));
    }
}
