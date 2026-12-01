<?php

namespace App\Console\Commands\Backup\Stored;

use App\Console\Commands\Backup\RestoresIntoNewProject;
use App\Console\Commands\Backup\Template\TemplateStore;
use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Backup\Stored\ProjectBackupCatalog;
use App\Lib\Backup\Stored\ProjectBackupRestore;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredRecord;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\TemplateSource;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class RestoreIntoCommand extends Command
{
    use ConfirmsChanges;
    use RestoresIntoNewProject;
    use TemplateStore;

    protected $signature = 'backup:stored:restore-into
        {project : The name the project had on the engine that wrote the backup}
        {backup : The backup\'s id on that engine}
        {--container= : Backup container id or name; the default one when omitted}
        {--as= : The new project\'s account name; the name it had when omitted}
        {--domain= : The new project\'s main domain}
        {--force : Skip confirmation}';

    protected $description = 'Make a new project from a project backup in a backup store, whichever engine wrote it, in-process';

    /** The new project's limits, with the options `project:limit:set` takes. */
    public function __construct()
    {
        $this->signature .= self::limitOptions();

        parent::__construct();
    }

    public function handle(ProjectBackupCatalog $catalog, ProjectRestore $restore): int
    {
        try {
            $stored = $catalog->find($this->storeOrFail(), (string) $this->argument('project'), (string) $this->argument('backup'));
            ProjectBackupRestore::assertRestorable($stored);
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        }
        $newUsername = trim((string) $this->option('as')) ?: $stored->manifest->username();
        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("Make a new project '{$newUsername}' from {$stored->location->label()}?")) {
            $this->info('Cancelled.');

            return 0;
        }

        return $this->restoreFrom($restore, $stored, $newUsername);
    }

    private function restoreFrom(ProjectRestore $restore, StoredBackup $stored, string $newUsername): int
    {
        $source = TemplateSource::of($stored);
        try {
            $target = $restore->restoreNowFrom($source, StoredRecord::record($stored), $this->newProjectInput($source, $newUsername));
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->info("{$stored->name()} restored into project '{$target->username}' ({$target->domain}).");

        return 0;
    }
}
