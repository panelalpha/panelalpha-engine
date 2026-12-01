<?php

namespace App\Console\Commands\Backup\Template;

use App\Lib\Backup\Template\TemplateCreation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateCommand extends Command
{
    use TemplateStore;

    protected $signature = 'backup:template:create
        {project : The project to write}
        {name : The template\'s name in the store}
        {--container= : Backup container id or name; the default one when omitted}';

    protected $description = 'Write a project into a backup store as a named template, in-process';

    public function handle(TemplateCreation $creation): int
    {
        $project = User::findByUsername((string) $this->argument('project'));
        if ($project === null) {
            $this->error("Project '{$this->argument('project')}' not found.");

            return 1;
        }

        try {
            $template = $creation->create($project, $this->storeOrFail(), (string) $this->argument('name'), null);
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?? $e->getMessage());

            return 1;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info("Template '{$template['name']}' written to container #{$template['container_id']}, ".self::bytes($template['size_bytes']).'.');

        return 0;
    }
}
