<?php

namespace App\Console\Commands\Backup\Template;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Exceptions\ProblemException;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Backup\Template\WordPressAdmin;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class FillCommand extends Command
{
    use ConfirmsChanges;
    use TemplateStore;
    use WordPressAdminOptions;

    protected $signature = 'backup:template:fill
        {name : Template name}
        {--container= : Backup container id or name; the default one when omitted}
        {--into= : The empty project to fill}
        {--admin-user= : A WordPress template\'s administrator login}
        {--admin-email= : A WordPress template\'s administrator e-mail}
        {--force : Skip confirmation}';

    protected $description = 'Fill a project that holds nothing yet from a template in a backup store, in-process';

    public function handle(TemplateLibrary $library, TemplateRestore $restore): int
    {
        $username = trim((string) $this->option('into'));
        if ($username === '') {
            $this->error('Pass the project to fill with --into.');

            return 1;
        }
        $target = User::findByUsername($username);
        if ($target === null) {
            $this->error("Project '{$username}' not found.");

            return 1;
        }
        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        try {
            $template = $library->find($this->storeOrFail(), (string) $this->argument('name'));
            $template->assertReadable('name');
            $admin = $this->admin($template);
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("Fill project '{$target->username}' from {$template->location->label()}?")) {
            $this->info('Cancelled.');

            return 0;
        }

        return $this->fill($restore, $target, $template, $admin);
    }

    private function fill(TemplateRestore $restore, User $target, StoredBackup $template, ?WordPressAdmin $admin): int
    {
        try {
            $outcome = $restore->fillNow($target, $template, $admin);
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info("Project '{$target->username}' filled from {$template->location->label()} ({$target->domain}).");
        $this->reportAdmin($outcome['wordpress'] ?? []);

        return 0;
    }

    /** @param  array{admin_login?: string, admin_error?: string}  $wordpress */
    private function reportAdmin(array $wordpress): void
    {
        if (isset($wordpress['admin_login'])) {
            $this->info("WordPress administrator: {$wordpress['admin_login']}");
        }
        if (isset($wordpress['admin_error'])) {
            $this->warn("The WordPress administrator was not set: {$wordpress['admin_error']}");
        }
    }

    private static function reason(ValidationException $e): string
    {
        if ($e instanceof ProblemException && isset($e->problems[0]['message'])) {
            return (string) $e->problems[0]['message'];
        }

        return (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage());
    }
}
