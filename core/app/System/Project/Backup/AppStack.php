<?php

namespace App\System\Project\Backup;

use App\System\Project as UserProject;
use App\System\Project\Dind\ContainerOperations;

/**
 * The account's inner compose stack; a start resumes what a stop stopped, and a stack found stopped that nobody asked
 * to stop, as a backup or a restore whose worker died leaves it.
 */
class AppStack
{
    private bool $stoppedServices = false;

    public function __construct(
        private UserProject $project,
    ) {}

    public function stop(): void
    {
        $containers = $this->containers();
        $this->stoppedServices = $containers->composeStop() || $this->stoppedServices || $this->leftStopped($containers);
    }

    public function start(): void
    {
        if (! $this->stoppedServices) {
            return;
        }

        $this->containers()->composeStart();
        $this->stoppedServices = false;
    }

    public function stoppedServices(): bool
    {
        return $this->stoppedServices;
    }

    /** Whether start() has anything to start: not when nothing ran, nor when the app was stopped on request. */
    public function willStart(): bool
    {
        return $this->stoppedServices;
    }

    /** Starts the stack whatever this process stopped: the one that stopped it is gone. */
    public function resume(): void
    {
        $this->containers()->composeStart();
        $this->stoppedServices = false;
    }

    /** Run when the task of a backup or a restore whose worker died is retired, so its app does not stay down. */
    public function startIfLeftStopped(): void
    {
        $containers = $this->containers();
        if ($this->leftStopped($containers)) {
            $containers->composeStart();
        }
    }

    /** A suspended project's app is stopped on purpose, as one stopped on request. */
    private function leftStopped(ContainerOperations $containers): bool
    {
        $user = $this->project->model();

        return ! $user->isSuspended() && ! $user->isAppStoppedByRequest() && $containers->hasStoppedServices();
    }

    private function containers(): ContainerOperations
    {
        $dind = DindRuntime::of($this->project);

        return new ContainerOperations($dind, $dind->shell());
    }
}
