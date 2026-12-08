<?php

namespace App\Console\Commands\Backup\Template;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\Lib\Backup\Template\TemplateRemoval;
use Illuminate\Console\Command;
use Throwable;

class DeleteCommand extends Command
{
    use ConfirmsChanges;
    use TemplateStore;

    protected $signature = 'backup:template:delete
        {name : Template name}
        {--container= : Backup container id or name; the default one when omitted}
        {--force : Skip confirmation}';

    protected $description = 'Delete a template from a backup store, in-process';

    public function handle(TemplateRemoval $removal): int
    {
        $container = $this->storeOrFail();
        $name = (string) $this->argument('name');

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("Delete template '{$name}' from container #{$container->id}? No engine can restore it afterwards.")) {
            $this->info('Cancelled.');

            return 0;
        }

        try {
            $removal->remove($container, $name);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info("Template '{$name}' deleted.");

        return 0;
    }
}
