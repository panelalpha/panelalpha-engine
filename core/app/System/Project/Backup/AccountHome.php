<?php

namespace App\System\Project\Backup;

use App\Exceptions\DockerErrorException;
use App\Support\JobDeadline;
use App\System\Privileged;
use App\System\Project as UserProject;

/** Root work on exact paths under the account's home. */
abstract class AccountHome
{
    /** GNU tar's "some files differ": with --create, files changed, shrank or went away while tar read them. */
    private const int TAR_FILES_DIFFER = 1;

    public function __construct(
        protected UserProject $project,
        protected JobDeadline $deadline,
    ) {}

    public function path(string $relative): string
    {
        return $this->home().'/'.ltrim($relative, '/');
    }

    protected function home(): string
    {
        return rtrim($this->project->homeDirPath(), '/');
    }

    protected function existsOnHost(string $path): bool
    {
        return $this->project->system()->runProcess(Privileged::files()->exists($path))->getExitCode() === 0;
    }

    /**
     * A createArchive request on the step's budget. A live site writes while tar reads it, so files that changed under
     * tar are what it warned about, not a failure: the archive holds every other file, and those as they were read.
     * Exit 1 counts as that only when tar alone spoke, as a wrapper like ionice exits 1 too without running tar.
     *
     * @param  list<string>  $request
     * @return list<string> tar's warnings, none after a clean run
     *
     * @throws \Exception
     */
    protected function archiveTree(array $request): array
    {
        $process = $this->project->system()->runProcess($request, [], $this->deadline->stepSeconds());
        if ($process->isSuccessful()) {
            return [];
        }
        $output = $process->getErrorOutput() ?: $process->getOutput();
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output)), static fn (string $line): bool => $line !== ''));
        $onlyTar = $lines !== [] && preg_grep('~^(\S*/)?tar: ~', $lines, PREG_GREP_INVERT) === [];
        if ($process->getExitCode() !== self::TAR_FILES_DIFFER || ! $onlyTar) {
            throw DockerErrorException::orPlainFailure($output);
        }

        return $lines;
    }
}
