<?php

namespace App\System\Project;

use App\System\Project as UserProject;

/**
 * A command run as the account where the project's own code runs, never on the host: a DinD project's account
 * container through the account's shell, a classic project's container as its uid:gid, the home at the same path.
 */
final class AsAccount
{
    public function __construct(private readonly UserProject $project) {}

    /** @param  list<string>  $cmd */
    public function exec(array $cmd, int $timeout): string
    {
        $runtime = $this->project->runtime();

        return $runtime instanceof PhpHosting
            ? $this->inClassicContainer($runtime, $cmd, $timeout)
            : $this->dind()->shell()->execAsUser($cmd, [], $timeout);
    }

    /**
     * exec() whose output never reaches the deploy log under way.
     *
     * @param  list<string>  $cmd
     */
    public function execQuiet(array $cmd, int $timeout): string
    {
        $runtime = $this->project->runtime();

        return $runtime instanceof PhpHosting
            ? $this->inClassicContainer($runtime, $cmd, $timeout)
            : $this->dind()->shell()->execAsUserQuiet($cmd, [], $timeout);
    }

    /** @param  list<string>  $cmd */
    private function inClassicContainer(PhpHosting $runtime, array $cmd, int $timeout): string
    {
        [$uid, $gid] = $this->project->model()->linuxIds();

        return $this->project->system()->exec($runtime->execArgv($cmd, $uid.':'.$gid), [], $timeout);
    }

    private function dind(): Dind
    {
        $runtime = $this->project->runtime();
        if (! $runtime instanceof Dind) {
            throw new \LogicException('A project that does not run in DinD has no account shell to run a command in.');
        }

        return $runtime;
    }
}
