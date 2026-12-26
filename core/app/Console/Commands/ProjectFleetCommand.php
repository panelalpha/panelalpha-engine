<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SelectsProjects;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Do one thing to one project, or to every project on the engine. A project that throws is reported and the run
 * continues, so a fleet-wide fix does not stop at the first broken account.
 */
abstract class ProjectFleetCommand extends Command
{
    use SelectsProjects;

    /** The one thing this command does to a project. */
    abstract protected function applyTo(User $user): void;

    /** Printed before the project is touched. */
    abstract protected function progress(User $user): string;

    /** Printed after it succeeds. */
    protected function finished(User $user): string
    {
        return '  Finished.';
    }

    /**
     * Whether the command changes what a deploy writes or starts. It then holds the project's deploy lock, and a
     * project being deployed, backed up or restored fails instead.
     */
    protected function excludesDeploys(): bool
    {
        return false;
    }

    /** Run once before the loop, after the projects are known; a throw here ends the command. */
    protected function beforeAll(): void {}

    /** Run once after the loop, whether or not every project succeeded. */
    protected function afterAll(): void {}

    /**
     * The line that reports a failed turn. It names the project, so a failure is findable in a run over every project,
     * and carries the reason: the panel and webserver.sh read only the last lines of a run.
     */
    protected function failed(User $user, \Throwable $e): string
    {
        return sprintf("Project '%s' failed: %s", $user->username, $e->getMessage());
    }

    public function handle(): int
    {
        $projects = $this->selectedProjects();
        if ($projects === null) {
            return 1;
        }

        $this->beforeAll();

        $ok = true;
        foreach ($projects as $selected) {
            $ok = $this->runFor($selected) && $ok;
        }

        $this->afterAll();

        return (int) ! $ok;
    }

    /** One project's turn of the loop: false when it failed, said; a project deleted since the list was read is skipped. */
    protected function runFor(User $selected): bool
    {
        $user = $this->stillThere($selected);
        if ($user === null) {
            return true;
        }
        try {
            $this->output->write($this->progress($user)."\n");
            $this->takeTurn($user);
            $this->info($this->finished($user));
        } catch (\Throwable $e) {
            $this->error($this->failed($user, $e));

            return false;
        }

        return true;
    }

    private function takeTurn(User $user): void
    {
        $lock = $this->excludesDeploys() ? DeployLock::acquireFor((string) $user->username, DeployLock::HOLDER_ENGINE_UPDATE) : null;
        try {
            $this->applyTo($user);
        } finally {
            $lock?->release();
        }
    }

    /**
     * The project as it is now, or null, said, when it was deleted since the run read the list: a long run would
     * otherwise recreate the account of a project deleted while it ran.
     */
    private function stillThere(User $selected): ?User
    {
        $user = $selected->fresh();
        if ($user === null) {
            $this->warn("Skipping '{$selected->username}': the project no longer exists.");
        }

        return $user;
    }
}
