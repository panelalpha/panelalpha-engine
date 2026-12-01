<?php

namespace App\Console\Commands\Backup\Stored;

use App\Console\Commands\Backup\Template\TemplateStore;
use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Exceptions\ProblemException;
use App\Lib\Backup\Stored\ProjectBackupCatalog;
use App\Lib\Backup\Stored\ProjectBackupRestore;
use App\Lib\Backup\Stored\StoredBackup;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class FillCommand extends Command
{
    use ConfirmsChanges;
    use TemplateStore;

    protected $signature = 'backup:stored:fill
        {project : The name the project had on the engine that wrote the backup}
        {backup : The backup\'s id on that engine}
        {--container= : Backup container id or name; the default one when omitted}
        {--into= : The empty project to fill}
        {--force : Skip confirmation}';

    protected $description = 'Fill a project that holds nothing yet from a project backup in a backup store, in-process';

    public function handle(ProjectBackupCatalog $catalog, ProjectBackupRestore $restore): int
    {
        $target = User::findByUsername(trim((string) $this->option('into')));
        if ($target === null) {
            $this->error('Pass the project to fill with --into: '.(trim((string) $this->option('into')) === '' ? 'none was named.' : 'that project was not found.'));

            return 1;
        }
        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        try {
            $stored = $catalog->find($this->storeOrFail(), (string) $this->argument('project'), (string) $this->argument('backup'));
            ProjectBackupRestore::assertRestorable($stored);
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("Fill project '{$target->username}' from {$stored->location->label()}?")) {
            $this->info('Cancelled.');

            return 0;
        }

        return $this->fill($restore, $target, $stored);
    }

    private function fill(ProjectBackupRestore $restore, User $target, StoredBackup $stored): int
    {
        try {
            $restore->fillNow($target, $stored);
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
        $this->info("Project '{$target->username}' filled from {$stored->location->label()} ({$target->domain}).");

        return 0;
    }

    private static function reason(ValidationException $e): string
    {
        if ($e instanceof ProblemException && isset($e->problems[0]['message'])) {
            return (string) $e->problems[0]['message'];
        }

        return (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage());
    }
}
