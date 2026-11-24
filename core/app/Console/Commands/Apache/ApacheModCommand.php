<?php

namespace App\Console\Commands\Apache;

use App\Console\Commands\ProjectFleetCommand;
use App\Models\User;
use App\System\Project\PhpHosting;

/**
 * Turn an Apache module on or off for one project or all of them.
 *
 * The two commands differed in one verb and one method call.
 */
abstract class ApacheModCommand extends ProjectFleetCommand
{
    private bool $skipped = false;

    /** `Enabling` or `Disabling`, as the progress line starts. */
    abstract protected function doing(): string;

    /** `enabled` or `disabled`, as the finished line ends. */
    abstract protected function done(): string;

    abstract protected function applyMod(User $user, string $mod): void;

    protected function mod(): string
    {
        return (string) $this->argument('mod');
    }

    protected function progress(User $user): string
    {
        return $this->doing()." mod '{$this->mod()}' for project '{$user->username}'...";
    }

    /** A container project has no Apache: one named is refused, and --all passes over it. */
    protected function applyTo(User $user): void
    {
        $this->skipped = ! $user->project()->runtime() instanceof PhpHosting;
        if ($this->skipped && $this->option('project')) {
            throw new \RuntimeException("Apache modules are for PHP hosting projects; '{$user->username}' is a container project, which runs no Apache.");
        }
        if ($this->skipped) {
            return;
        }

        $this->applyMod($user, $this->mod());
        $user->project()->reloadApache();
    }

    protected function finished(User $user): string
    {
        return $this->skipped
            ? '  Skipped: a container project runs no Apache.'
            : '  Mod '.$this->done().'.';
    }
}
