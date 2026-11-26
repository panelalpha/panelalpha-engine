<?php

namespace App\Lib\Deploy\Plan;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\LogStorage;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Workload\WorkloadDecision;
use Illuminate\Support\Facades\Log;

/**
 * One deploy's plan and what the deploy turned out to do, beside latest.json in `plan.json`. The first prepare of a deploy
 * writes the plan as detection finishes, before anything it runs can fail; a later one, a fallback's, starts the outcome
 * again from its own decision; each step that corrects the plan writes the outcome. Nothing here may fail a deploy, so a
 * fault is a debug line.
 */
final class DeployOutcome
{
    private function __construct(private readonly DeployLogPaths $paths, private readonly string $deployId) {}

    public static function of(?DeployLogger $logger): ?self
    {
        return $logger === null ? null : new self(new DeployLogPaths($logger->getUsername()), $logger->getDeployId());
    }

    /**
     * What a prepare's decision makes of the project at $projectDir, run as $workload says, written as detection
     * finishes; a project no workload is given for runs as a web project.
     *
     * @param  array<string, mixed>  $decision
     */
    public function prepared(array $decision, string $projectDir, ?string $sourceUrl, ?WorkloadDecision $workload = null): void
    {
        $this->safely(function () use ($decision, $projectDir, $sourceUrl, $workload): void {
            $spec = DeploySpec::fromDecision($decision, ProjectContext::at($projectDir, $sourceUrl));
            $spec = $workload === null ? $spec : $spec->runAs($workload->workload, $workload->services);
            $recorded = $this->read();
            $this->write($recorded['planned'] ?? $spec, $spec, ($recorded['prepares'] ?? 0) + 1);
        });
    }

    /** The port the prepare routed the site to, where its decision named none: the plan's too on the first prepare. */
    public function routed(int $port): void
    {
        $this->safely(function () use ($port): void {
            $recorded = $this->read();
            if ($recorded !== null) {
                $planned = $recorded['prepares'] === 1 ? $recorded['planned']->withRoutedPort($port) : $recorded['planned'];
                $this->write($planned, $recorded['actual']->withRoutedPort($port), $recorded['prepares']);
            }
        });
    }

    /**
     * Served as the host build's plan says, from $served, the decision it was applied to, on the port it is published on.
     *
     * @param  array<string, mixed>  $served
     */
    public function served(ServePlan $plan, array $served, int $port): void
    {
        $this->correct(static fn (DeploySpec $actual): DeploySpec => $actual->withServing($plan, $served, $port));
    }

    /** The host build installed with $manager instead of the one planned. */
    public function installedWith(string $manager): void
    {
        $this->correct(static fn (DeploySpec $actual): DeploySpec => $actual->withPackageManager($manager));
    }

    public function listensOn(int $port): void
    {
        $this->correct(static fn (DeploySpec $actual): DeploySpec => $actual->withPort($port));
    }

    /**
     * Run as the previous version, started again with its workload, on its port, when this deploy's new version did
     * not come up.
     *
     * @param  list<string>  $workerServices
     */
    public function ranAs(string $workload, array $workerServices, ?int $port): void
    {
        $this->correct(static fn (DeploySpec $actual): DeploySpec => $actual->runAs($workload, $workerServices)->withPort($port));
    }

    /**
     * This deploy's plan and outcome, and how many prepares it ran; null when it made none.
     *
     * @return ?array{planned: DeploySpec, actual: DeploySpec, prepares: int}
     */
    public function read(): ?array
    {
        $path = $this->paths->plan();
        $stored = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (! is_array($stored) || ($stored['deploy_id'] ?? null) !== $this->deployId) {
            return null;
        }
        $planned = DeploySpec::fromArray($stored['planned'] ?? null);
        $actual = DeploySpec::fromArray($stored['actual'] ?? null);

        $prepares = is_int($stored['prepares'] ?? null) ? $stored['prepares'] : 1;

        return $planned === null || $actual === null ? null : ['planned' => $planned, 'actual' => $actual, 'prepares' => $prepares];
    }

    /** @param  \Closure(DeploySpec): DeploySpec  $change */
    private function correct(\Closure $change): void
    {
        $this->safely(function () use ($change): void {
            $recorded = $this->read();
            if ($recorded !== null) {
                $this->write($recorded['planned'], $change($recorded['actual']), $recorded['prepares']);
            }
        });
    }

    private function write(DeploySpec $planned, DeploySpec $actual, int $prepares): void
    {
        LogStorage::replace($this->paths->plan(), (string) json_encode([
            'deploy_id' => $this->deployId,
            'prepares' => $prepares,
            'planned' => $planned->toArray(),
            'actual' => $actual->toArray(),
        ]));
    }

    private function safely(\Closure $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            Log::debug('Deploy plan not recorded: '.$e->getMessage());
        }
    }
}
