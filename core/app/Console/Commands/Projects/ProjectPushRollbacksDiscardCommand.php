<?php

namespace App\Console\Commands\Projects;

use App\Console\Commands\Concerns\ConfirmsChanges;
use App\System;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * The way out of a push that could not restore its target's databases: it keeps their dumps in the core container,
 * and every later push to that target refuses to run until they are gone. Once the databases are as they should be
 * (restored by hand from the dumps, or from a backup), this removes them.
 */
class ProjectPushRollbacksDiscardCommand extends Command
{
    use ConfirmsChanges;

    protected $signature = 'project:push-rollbacks:discard {project : The push target the dumps were kept for} {--force : Skip the confirmation}';

    protected $description = 'Remove the database rollback dumps a failed push kept for its target, so the target can be pushed to again';

    public function handle(System $system): int
    {
        $project = trim((string) $this->argument('project'));
        if (preg_match('/\A[a-z0-9][a-z0-9_-]*\z/i', $project) !== 1) {
            $this->error("'{$project}' is not a project name.");

            return 1;
        }

        $dir = $system->pushRollbacksDirPath().'/'.$project;
        if (! is_dir($dir) && ! is_link($dir)) {
            $this->info("No push left rollback dumps for '{$project}'.");

            return 0;
        }

        if ($this->refusedWithoutConfirmation()) {
            return 1;
        }
        if (! $this->option('force') && ! $this->confirm("The rollback dumps in {$dir} will be removed for good, are you sure?")) {
            return 0;
        }

        $removed = is_link($dir) ? @unlink($dir) : File::deleteDirectory($dir);
        if (! $removed) {
            $this->error("Could not remove {$dir}.");

            return 1;
        }

        $this->info("The rollback dumps of '{$project}' are gone; it can be pushed to again.");

        return 0;
    }
}
