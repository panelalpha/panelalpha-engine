<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Project as UserProject;
use App\System\Project\Git\Path as GitPath;
use App\System\Project\Git\WorkTree;

/**
 * The panel API's view of a project's git checkout, done by {@see WorkTree}: this picks the work tree and runs
 * commands as the account in the project's own container, through the DinD shell or a classic project's container.
 */
class Git extends WorkTree
{
    protected UserProject $project;

    /** Without a path, the DinD app directory, or what the main domain serves: the rule WP-CLI uses. */
    public function __construct(UserProject $project, ?string $path = null)
    {
        $this->project = $project;
        $home = rtrim($project->homeDirPath(), '/');
        $trimmed = trim((string) $path);

        if ($trimmed === '') {
            $runtime = $project->runtime();
            if ($runtime instanceof Dind) {
                $this->absolutePath = $runtime->userAppDirPath();
            } else {
                $main = $project->model()->getMainDomain();
                $this->absolutePath = $home.($main?->getDocumentRoot() ?? '/public_html');
            }
        } else {
            $this->absolutePath = $project->resolvePath($trimmed);
        }

        $this->pathKey = GitPath::key($this->absolutePath, $home);
    }

    /**
     * The home itself holds the engine's ~/.panelalpha beside every site, so a checkout there, and a revert's
     * `git clean` of it, takes the engine's own files. It is refused for a change like a path outside the home is;
     * reading it, or disconnecting one made before, stays possible.
     *
     * @throws ProblemException
     */
    public function refuseEngineOwnedPath(): void
    {
        $home = rtrim($this->homeDirPath(), '/');
        $path = rtrim($this->absolutePath, '/');
        $engine = $home.'/.panelalpha';

        if ($path === $home || $path === $engine || str_starts_with($path, $engine.'/')) {
            throw ProblemException::one(
                'path',
                'path_not_a_checkout',
                $path === $home
                    ? "The project home itself cannot be a git checkout: it holds the engine's own .panelalpha beside every site. Give a folder inside it, such as the document root."
                    : 'The .panelalpha folder is the engine\'s own and cannot be a git checkout.',
            );
        }
    }

    protected function user(): ModelsUser
    {
        return $this->project->model();
    }

    protected function system(): EngineSystem
    {
        return $this->project->system();
    }

    protected function homeDirPath(): string
    {
        return $this->project->homeDirPath();
    }

    protected function runCommand(array $cmd, int $timeout): string
    {
        $runtime = $this->project->runtime();

        return $runtime instanceof PhpHosting
            ? $this->runInContainer($runtime, $cmd, $timeout)
            : $this->dind()->shell()->execAsUser($cmd, [], $timeout);
    }

    protected function runQuietCommand(array $cmd, int $timeout): string
    {
        $runtime = $this->project->runtime();

        return $runtime instanceof PhpHosting
            ? $this->runInContainer($runtime, $cmd, $timeout)
            : $this->dind()->shell()->execAsUserQuiet($cmd, [], $timeout);
    }

    /**
     * A classic project's git, in its own container as the account, where the home is at the same path: whatever the
     * checkout's config makes git start runs with no more reach than the project's own code.
     *
     * @param  list<string>  $cmd
     */
    private function runInContainer(PhpHosting $runtime, array $cmd, int $timeout): string
    {
        [$uid, $gid] = $this->user()->linuxIds();

        return $this->project->system()->exec($runtime->execArgv($cmd, $uid.':'.$gid), [], $timeout);
    }

    private function dind(): Dind
    {
        $runtime = $this->project->runtime();
        if (! $runtime instanceof Dind) {
            throw new \LogicException('A project that does not run in DinD has no account shell to run git in.');
        }

        return $runtime;
    }
}
