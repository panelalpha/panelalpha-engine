<?php

namespace App\Console\Commands\Projects;

use App\Console\Commands\Concerns\ProjectOptions;
use App\Console\Commands\ProjectFleetCommand;
use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\InstallOnceBootScript;

/**
 * Stops a restart from repeating the first deploy's install commands in the container projects an older engine
 * deployed once ({@see InstallOnceBootScript}). No app is restarted. Safe to run again.
 */
class InstallOnceCommand extends ProjectFleetCommand
{
    protected $signature = 'projects:install-once'.ProjectOptions::SIGNATURE;

    protected $description = 'Stop a restart from running the install commands of the first deploy again in projects an older version deployed once';

    private string $outcome = '';

    protected function progress(User $user): string
    {
        return "Checking the install commands of '{$user->username}'...";
    }

    protected function excludesDeploys(): bool
    {
        return true;
    }

    protected function applyTo(User $user): void
    {
        $runtime = $user->project(app(System::class))->runtime();
        $script = $runtime instanceof Dind ? new InstallOnceBootScript($runtime) : null;
        if ($script === null || ! $script->isNeeded()) {
            $this->outcome = '  Nothing to change.';

            return;
        }
        if (! $script->correct()) {
            $this->warn("  '{$user->username}' does not run, so its next start repeats its install commands; rebuild it instead of starting it.");
            $this->outcome = '  Not changed.';

            return;
        }
        $this->outcome = '  A restart no longer runs them.';
    }

    protected function finished(User $user): string
    {
        return $this->outcome;
    }
}
