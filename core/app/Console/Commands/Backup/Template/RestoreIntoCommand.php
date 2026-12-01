<?php

namespace App\Console\Commands\Backup\Template;

use App\Console\Commands\Backup\RestoresIntoNewProject;
use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Backup\Template\Template;
use App\Lib\Backup\Template\TemplateBackup;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Lib\Backup\Template\WordPressAdmin;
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

    protected $signature = 'backup:template:restore-into
        {name : Template name}
        {--container= : Backup container id or name; the default one when omitted}
        {--as= : The new project\'s account name}
        {--domain= : The new project\'s main domain}
        {--admin-user= : A WordPress template\'s administrator login}
        {--admin-email= : A WordPress template\'s administrator e-mail}
        {--force : Skip confirmation}';

    protected $description = 'Make a new project from a template in a backup store, in-process';

    /** The new project's limits, with the options `project:limit:set` takes. */
    public function __construct()
    {
        $this->signature .= self::limitOptions();

        parent::__construct();
    }

    public function handle(TemplateLibrary $library, ProjectRestore $restore): int
    {
        $newUsername = trim((string) $this->option('as'));
        if ($newUsername === '') {
            $this->error('Pass the new project name with --as.');

            return 1;
        }
        try {
            $template = $library->find($this->storeOrFail(), (string) $this->argument('name'));
            $admin = $this->admin($template);
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        }
        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("Make a new project '{$newUsername}' from template '{$template->name()}'?")) {
            $this->info('Cancelled.');

            return 0;
        }

        return $this->restoreFrom($restore, TemplateSource::of($template, $admin), $template, $newUsername);
    }

    private function restoreFrom(ProjectRestore $restore, TemplateSource $source, Template $template, string $newUsername): int
    {
        try {
            $target = $restore->restoreNowFrom($source, TemplateBackup::record($template), $this->newProjectInput($source, $newUsername));
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info("Template '{$template->name()}' restored into project '{$target->username}' ({$target->domain}).");
        if ($source->adminLogin() !== null) {
            $this->info("WordPress administrator: {$source->adminLogin()}");
        }
        if ($source->adminError() !== null) {
            $this->warn("The WordPress administrator was not set: {$source->adminError()}");
        }

        return 0;
    }

    /** A WordPress template needs its administrator; the password is asked for, never taken as an option. */
    private function admin(Template $template): ?WordPressAdmin
    {
        if (! $template->manifest->isWordPress()) {
            return null;
        }
        $user = trim((string) $this->option('admin-user'));
        $email = trim((string) $this->option('admin-email'));
        if ($user === '' || $email === '') {
            throw ValidationException::withMessages(['admin-user' => ["Template '{$template->name()}' is a WordPress: pass --admin-user and --admin-email."]]);
        }

        return new WordPressAdmin($user, $email, (string) $this->secret('The administrator\'s password (at least 8 characters)'));
    }
}
