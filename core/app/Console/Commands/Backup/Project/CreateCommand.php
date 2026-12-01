<?php

namespace App\Console\Commands\Backup\Project;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\DeployAlreadyRunningException;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\User;
use Illuminate\Console\Command;
use LogicException;
use Throwable;

class CreateCommand extends Command
{
    protected $signature = 'project:backup:create
        {project : Project username}
        {--container= : Backup container id or name (default: the default store)}';

    protected $description = 'Create a full project backup in-process';

    public function handle(): int
    {
        $username = (string) $this->argument('project');
        $containerIdOrName = $this->stringOption('container');

        $user = User::query()->where('username', $username)->first();
        if ($user === null) {
            $this->error("Project '{$username}' not found.");

            return 1;
        }

        $container = BackupContainer::namedOrDefault($containerIdOrName);
        if ($container === null) {
            $this->error($containerIdOrName === null
                ? 'This server has no default backup container; name one with --container.'
                : "Backup container '{$containerIdOrName}' not found.");

            return 1;
        }

        if ($container->read_only) {
            $this->error(BackupContainerReadOnlyException::of($container, "no backup of '{$username}' was taken into it")->getMessage());

            return 1;
        }

        $backup = BackupRecord::prepare($user, $container, 'artisan');

        try {
            $user->project()->backup($backup)->runOrDiscard();
        } catch (DeployAlreadyRunningException $e) {
            $this->error($e->getMessage());

            return 1;
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return 1;
        } catch (Throwable) {
            $backup->refresh();
        }

        $backup = $backup->fresh(['items']);

        $this->info("Backup created (ID: {$backup->id}, status: {$backup->backupStatus()}).");
        if ($backup->error !== null) {
            $this->line('Error: '.$backup->error);
        }

        return $backup->backupStatus() === 'completed' ? 0 : 1;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
