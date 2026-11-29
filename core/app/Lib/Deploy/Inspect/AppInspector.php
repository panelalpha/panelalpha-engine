<?php

namespace App\Lib\Deploy\Inspect;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Detect\DeployRefusal;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Inspect\Report\AppConfigOrigin;
use App\Lib\Deploy\Inspect\Report\ApplicationReport;
use App\Lib\Deploy\Inspect\Report\EnvironmentReport;
use App\Lib\Deploy\Inspect\Report\MarkerFiles;
use App\Lib\Deploy\Inspect\Report\PortsReport;
use App\Lib\Deploy\Inspect\Report\ResourcesReport;
use App\Lib\Deploy\Inspect\Report\ServicesReport;
use App\Lib\Deploy\Inspect\Report\WorkloadReport;
use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\Metadata\MetadataRegistry;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Deploy\Workload\WorkloadDecision;
use App\Lib\Findings\Finding;
use App\Models\User;
use InvalidArgumentException;

/**
 * What an application is and what the engine would run with it, by DetectProjectStrategy's own code.
 * It only reads, returning .env keys but never values.
 */
final class AppInspector
{
    public const DETECTION_FAILED = 'detection_failed';

    public const MANIFEST_INVALID = 'manifest_invalid';

    /** Keys reported from .env files. A generated file can hold thousands. */
    public const MAX_ENV_KEYS = EnvironmentReport::MAX_KEYS;

    /**
     * A DeployPlan or a `$recipe` previews that deploy rather than the default one; $project's settings are planned as
     * its next deploy plans them.
     *
     * @return array{
     *   application: array<string, mixed>,
     *   plan: array<string, mixed>,
     *   metadata: array<string, mixed>,
     *   ports: array<string, mixed>,
     *   services: list<array<string, mixed>>,
     *   environment: array<string, mixed>,
     *   files: list<string>,
     *   workload: array{declared: ?string, suggested: ?string, libraries: list<string>, reason: ?string},
     *   resources: array{memory_mb: ?int, declared_in: ?string},
     * }
     */
    public static function inspect(
        string $projectDir,
        ?string $repoUrl = null,
        ?DeployPlan $plan = null,
        ?string $recipe = null,
        ?User $project = null
    ): array {
        $projectDir = rtrim($projectDir, '/');

        return AccountHomeRead::confinedTo($projectDir, static fn (): array => self::report($projectDir, $repoUrl, $plan, $recipe, $project));
    }

    /**
     * The plan is applied as in the deploy, or the preview would show build commands the deploy will not run.
     * `plan` is the deploy plan a deploy of these files would start from ({@see DeploySpec}); `metadata` is which
     * application the directory holds, independent of what the engine does with it.
     *
     * @return array{
     *   application: array<string, mixed>,
     *   plan: array<string, mixed>,
     *   metadata: array<string, mixed>,
     *   ports: array<string, mixed>,
     *   services: list<array<string, mixed>>,
     *   environment: array<string, mixed>,
     *   files: list<string>,
     *   workload: array{declared: ?string, suggested: ?string, libraries: list<string>, reason: ?string},
     *   resources: array{memory_mb: ?int, declared_in: ?string},
     * }
     */
    private static function report(string $projectDir, ?string $repoUrl, ?DeployPlan $plan, ?string $recipe, ?User $project): array
    {
        $context = ProjectContext::at($projectDir, $repoUrl);
        [$appConfig, $origin] = AppConfigOrigin::find($projectDir, $repoUrl);
        [$decision, $issue] = self::decide($projectDir, $repoUrl, $recipe);
        $decision = $plan?->applyToDecision($decision) ?? $decision;
        $ports = PortsReport::of($projectDir, $decision);

        return [
            'application' => (new ApplicationReport(
                $projectDir,
                $context,
                $decision,
                $origin,
                $appConfig,
                $issue,
                $plan,
                $recipe
            ))->build(),
            'plan' => self::planOf(self::withSettingsOf($project, $decision), $context, $appConfig, $project?->getWorkloadSetting()),
            'metadata' => MetadataRegistry::describe($context, self::runtimeOf($decision)),
            'ports' => $ports,
            'services' => ServicesReport::of($projectDir, self::composePathOf($decision)),
            'environment' => EnvironmentReport::of($projectDir, $decision),
            'files' => MarkerFiles::presentIn($projectDir),
            'workload' => WorkloadReport::of($context, $appConfig, $ports),
            'resources' => ResourcesReport::of($appConfig, $origin),
        ];
    }

    /**
     * $decision with $project's settings over it, as its deploy plans it.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function withSettingsOf(?User $project, array $decision): array
    {
        return $project === null ? $decision : ServeOverride::withSettingsOf($project, $decision);
    }

    /**
     * Run as the project's workload setting says, else its app config, as its deploy runs it.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function planOf(array $decision, ProjectContext $context, ?AppConfig $appConfig, ?string $workloadSetting): array
    {
        $workload = WorkloadDecision::resolve($workloadSetting, $appConfig?->workload(), self::repositoryCompose($decision));

        return DeploySpec::fromDecision($decision, $context)->runAs($workload->workload, $workload->services)->toArray();
    }

    /**
     * The compose file a compose project runs, as written; null for one the engine writes.
     *
     * @param  array<string, mixed>  $decision
     * @return ?array<string, mixed>
     */
    private static function repositoryCompose(array $decision): ?array
    {
        $path = self::composePathOf($decision);
        if ($path === null || ! in_array($decision['strategy'] ?? null, [Strategies::COMPOSE, Strategies::PAEMD], true)) {
            return null;
        }

        return ComposeYaml::parseFile($path) ?? [];
    }

    /**
     * A project the engine cannot resolve is a finding, not a server error.
     *
     * @return array{0: array<string, mixed>, 1: ?Finding}
     */
    private static function decide(
        string $projectDir,
        ?string $repoUrl = null,
        ?string $recipe = null
    ): array {
        try {
            return [DetectProjectStrategy::detect($projectDir, $repoUrl, $recipe), null];
        } catch (ManifestException $e) {
            return [ApplicationReport::undeployable(), DeployRefusal::findingOf($e, self::MANIFEST_INVALID)];
        } catch (InvalidArgumentException $e) {
            return [ApplicationReport::undeployable(), DeployRefusal::findingOf($e, self::DETECTION_FAILED)];
        }
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private static function composePathOf(array $decision): ?string
    {
        $path = $decision['compose_path'] ?? null;

        return is_string($path) ? $path : null;
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private static function runtimeOf(array $decision): ?string
    {
        $runtime = $decision['runtime'] ?? null;

        return is_string($runtime) ? $runtime : null;
    }
}
