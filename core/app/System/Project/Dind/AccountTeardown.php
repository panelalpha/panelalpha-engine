<?php

namespace App\System\Project\Dind;

use App\Exceptions\DockerErrorException;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Generation\CancelledGeneration;
use App\System\Project\Dind\Generation\GenerationState;
use App\System\Project\Dind\Generation\RoutingSnapshot;
use Illuminate\Support\Facades\Log;

/**
 * Inner application teardown on a cancelled deploy, and what a deleted account leaves on the host.
 *
 * Every step is best-effort and logged rather than thrown — same contract as Lib.
 */
final class AccountTeardown
{
    public function __construct(
        private DindProject $project,
    ) {}

    /**
     * Removes what a deleted account leaves outside its home: its node_modules volume on the host's daemon, its
     * caches and its ~/docker. Everything the account ran, pulled or built lives in that ~/docker, so nothing inside
     * it needs pruning first, and the host holds no images of the account's.
     */
    public function delete(): void
    {
        $this->purgeHostDockerCache();
    }

    /**
     * A cancelled deploy. A first deploy has its half-started stack taken down; a redeploy loses only the
     * containers it created, and what it moved is put back by its settle or the sweep. The account's dockerd stays.
     */
    public function cancelRunningDeploy(): void
    {
        if (! $this->isRedeploy()) {
            $this->abortRunningDeploy(stopInnerDocker: false);

            return;
        }
        (new CancelledGeneration($this->project))->remove();
        if ($this->stoppedWhenTheRedeployStarted()) {
            $this->stopRestartedApp();
        }
    }

    /**
     * A deploy step stopped for disk. A first deploy's stack is taken down as a cancel takes it, since nothing served
     * before it: what it started holds the images and keeps running, and the account stays over its limit after the
     * failure. Its volumes go too when this deploy made them all ({@see FirstDeployVolumes}). False for a redeploy,
     * whose containers may be the version still serving.
     */
    public function takeDownFirstDeployStack(): bool
    {
        if ($this->isRedeploy()) {
            return false;
        }
        $removeVolumes = $this->volumesAreAllThisDeploys();
        $this->tryStep($this->project->userAppCompose()->down($removeVolumes, removeOrphans: true), 120, true);

        return true;
    }

    /** A deploy that cannot be dated, or volumes that cannot be listed, keep the volumes. */
    private function volumesAreAllThisDeploys(): bool
    {
        $logger = $this->project->shell()->logger();
        $startedAt = $logger === null ? null : ($logger->recorded()['started_at'] ?? null);
        if ($logger === null || ! is_numeric($startedAt)) {
            return false;
        }
        try {
            $volumes = $this->project->accountDaemon()->listVolumes(60);
        } catch (\Exception $e) {
            Log::warning("Could not list {$this->project->username()}'s volumes after the disk limit: ".$e->getMessage());

            return false;
        }
        if ($volumes === []) {
            return false;
        }
        if (! FirstDeployVolumes::allMadeByTheDeploy($volumes, $this->project->userAppComposeProjectName(), (int) $startedAt)) {
            $logger->info('Kept the project\'s volumes, since some of them held data before this deploy started');

            return false;
        }
        $logger->info('Removing the volumes this deploy created with its stack, since what it wrote there counts against the disk limit');

        return true;
    }

    /** The app ran nothing when this redeploy started: whatever it started goes back to stopped. */
    private function stoppedWhenTheRedeployStarted(): bool
    {
        return (new GenerationState($this->project->username()))->get(GenerationState::STOPPED) !== null;
    }

    private function stopRestartedApp(): void
    {
        $this->tryStep($this->project->userAppCompose()->stop(), 120, true);
    }

    /** Decided from the project, not only the routing snapshot, which a redeploy takes a while after it started. */
    private function isRedeploy(): bool
    {
        return $this->project->userModel()->deploysAsUpgrade()
            || (new RoutingSnapshot($this->project))->entry() !== null;
    }

    /**
     * Volumes are removed only on request: a failed or cancelled redeploy of a
     * live project must not take its named volumes (database data) with it.
     */
    public function abortRunningDeploy(bool $stopInnerDocker = true, bool $removeVolumes = false): void
    {
        $this->tryStep($this->project->userAppCompose()->down($removeVolumes, removeOrphans: true), 120, true);
        $this->tryDaemonStep('build cache prune', static fn (AccountDaemon $daemon) => $daemon->pruneBuildCache(120));
        if ($stopInnerDocker) {
            $this->tryStep($this->project->engine()->storage()->stopEngineArgv(), 60, false);
        }
    }

    private function purgeHostDockerCache(): void
    {
        $username = $this->project->username();

        try {
            $commands = $this->project->engine()->storage()->hostCleanupArgvs($this->project->engineAccount());
        } catch (\Exception $e) {
            $this->reportHostDockerCacheFailure($username, $e);

            return;
        }

        foreach ($commands as $command) {
            try {
                $this->project->system()->exec($command, [], 300);
            } catch (\Exception $e) {
                $this->reportHostDockerCacheFailure($username, $e);
            }
        }
    }

    private function reportHostDockerCacheFailure(string $username, \Exception $e): void
    {
        Log::warning(
            "Could not purge host Docker cache for {$username}: ".$e->getMessage(),
        );
    }

    /**
     * @param  list<string>  $command
     */
    private function tryStep(array $command, int $timeout = 300, bool $asUser = false): void
    {
        try {
            if ($asUser) {
                $this->project->shell()->runProcessAsUser($command, [], $timeout);
            } else {
                $this->project->shell()->runProcess($command, [], $timeout);
            }
        } catch (\Exception $e) {
            Log::warning(
                "Dind delete step failed for {$this->project->username()}: ".$e->getMessage(),
                ['command' => $command],
            );
        }
    }

    /**
     * {@see tryStep()} for a request to the account's dockerd: the daemon refusing it, a stopped account included,
     * is quiet as a failed command's exit is.
     *
     * @param  \Closure(AccountDaemon): mixed  $request
     */
    private function tryDaemonStep(string $step, \Closure $request): void
    {
        try {
            $request($this->project->accountDaemon());
        } catch (DockerErrorException) {
        } catch (\Exception $e) {
            Log::warning(
                "Dind delete step failed for {$this->project->username()}: ".$e->getMessage(),
                ['step' => $step],
            );
        }
    }
}
