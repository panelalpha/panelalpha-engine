<?php

namespace App\Lib\Deploy\Plan;

use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\DetectAppPort;
use App\Lib\Deploy\EnvFile;
use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\PlatformCandidates;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\Serve\ServeResolvers;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Deploy\Workload\Workload;

/**
 * What a deploy does, in the engine's own vocabulary: the recipe and how it builds, serves and listens. Made from
 * detection's decision it is the deploy's plan; corrected as the deploy goes it is what the deploy turned out to do.
 * A worker serves nothing: it has no serve mode, no folder to serve and no port.
 */
final class DeploySpec
{
    public const BUILD_HOST = 'host';

    public const BUILD_IMAGE = 'image';

    public const BUILD_NONE = 'none';

    public const SERVE_STATIC = 'static';

    public const SERVE_SPA = 'spa';

    public const SERVE_PROCESS = 'process';

    public const BUILD_PATHS = [self::BUILD_HOST, self::BUILD_IMAGE, self::BUILD_NONE];

    public const SERVE_MODES = [self::SERVE_STATIC, self::SERVE_SPA, self::SERVE_PROCESS];

    /**
     * @param  list<string>  $candidates  the recipe ids that claim the project, best first
     * @param  list<string>  $workerServices  the services run as workers, judged by their process
     */
    public function __construct(
        public readonly ?string $recipe,
        public readonly string $strategy,
        public readonly ?string $runtime,
        public readonly array $candidates,
        public readonly ?string $packageManager,
        public readonly string $buildPath,
        public readonly ?string $installCommand,
        public readonly ?string $buildCommand,
        public readonly ?string $serveMode,
        public readonly ?string $outputDir,
        public readonly ?string $startCommand,
        public readonly ?int $port,
        public readonly ?string $appRoot,
        public readonly string $workload = Workload::WEB,
        public readonly array $workerServices = [],
    ) {}

    /**
     * The plan detection's decision makes. A host build is planned as the {@see ServePlan} its build would end with if it
     * writes what detection expects, with the project's `serve` and `output_directory` ({@see ServeOverride}) over it.
     *
     * @param  array<string, mixed>  $decision  as DetectProjectStrategy::detect() returns it, with the project's settings
     */
    public static function fromDecision(array $decision, ProjectContext $context): self
    {
        $strategy = (string) ($decision['strategy'] ?? Strategies::FALLBACK);
        $runtime = self::text($decision['runtime'] ?? null);
        $serveMode = self::predictedServeMode($strategy, $runtime);
        $buildPath = self::buildPathOf($decision, $strategy, $runtime);
        $port = $decision['port_hint'] ?? self::composePort($decision, $strategy, $context);

        $spec = new self(
            self::text($decision['platform'] ?? null),
            $strategy,
            $runtime,
            self::candidateIds($context),
            self::packageManagerOf($decision, $context),
            $buildPath,
            self::text($decision['install_command'] ?? null),
            self::text($decision['build_command'] ?? null),
            $serveMode,
            self::servedFolder($serveMode, $decision['output_directory'] ?? null),
            $serveMode === self::SERVE_PROCESS ? self::text($decision['start_command'] ?? null) : null,
            is_int($port) ? $port : null,
            AppRoot::relative($decision) ?: null,
        );

        return $buildPath === self::BUILD_HOST && DeployCompose::servedFromHostBuild($strategy, $runtime)
            ? $spec->servedAsPredicted($decision, $context)
            : $spec;
    }

    /**
     * Served as the host build's {@see ServePlan} says, from $served, the decision that plan was applied to, on $port.
     *
     * @param  array<string, mixed>  $served
     */
    public function withServing(ServePlan $plan, array $served, int $port): self
    {
        $mode = self::servedMode($plan);

        return $this->with([
            'runtime' => $plan->runtime,
            'serveMode' => $mode,
            'outputDir' => self::servedFolder($mode, $served['output_directory'] ?? null),
            'startCommand' => $mode === self::SERVE_PROCESS ? self::text($served['start_command'] ?? null) : null,
            'port' => $port,
        ]);
    }

    public function withPackageManager(string $manager): self
    {
        return $this->with(['packageManager' => $manager]);
    }

    public function withPort(?int $port): self
    {
        return $this->with(['port' => $port]);
    }

    /**
     * Run as $workload, with $workerServices judged by their process: a worker gives up what serving would have planned.
     *
     * @param  list<string>  $workerServices
     */
    public function runAs(string $workload, array $workerServices): self
    {
        return $this->with(['workload' => $workload, 'workerServices' => $workerServices]);
    }

    public function isWorker(): bool
    {
        return $this->workload === Workload::WORKER;
    }

    /** The port the site was routed to, where the decision named none. */
    public function withRoutedPort(int $port): self
    {
        return $this->port === null ? $this->withPort($port) : $this;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'recipe' => $this->recipe,
            'strategy' => $this->strategy,
            'runtime' => $this->runtime,
            'candidates' => $this->candidates,
            'package_manager' => $this->packageManager,
            'build_path' => $this->buildPath,
            'install_command' => $this->installCommand,
            'build_command' => $this->buildCommand,
            'serve_mode' => $this->serveMode,
            'output_dir' => $this->outputDir,
            'start_command' => $this->startCommand,
            'port' => $this->port,
            'app_root' => $this->appRoot,
            'workload' => $this->workload,
            'worker_services' => $this->workerServices,
        ];
    }

    /** Null for anything {@see toArray()} did not write. */
    public static function fromArray(mixed $stored): ?self
    {
        if (! is_array($stored) || ! is_string($stored['strategy'] ?? null)) {
            return null;
        }
        $candidates = is_array($stored['candidates'] ?? null) ? array_values(array_filter($stored['candidates'], 'is_string')) : [];
        $workload = Workload::isValid($stored['workload'] ?? null) ? $stored['workload'] : Workload::WEB;
        $workerServices = is_array($stored['worker_services'] ?? null) ? array_values(array_filter($stored['worker_services'], 'is_string')) : [];

        return new self(
            self::text($stored['recipe'] ?? null),
            $stored['strategy'],
            self::text($stored['runtime'] ?? null),
            $candidates,
            self::text($stored['package_manager'] ?? null),
            self::text($stored['build_path'] ?? null) ?? self::BUILD_NONE,
            self::text($stored['install_command'] ?? null),
            self::text($stored['build_command'] ?? null),
            $workload === Workload::WORKER ? null : (self::text($stored['serve_mode'] ?? null) ?? self::SERVE_PROCESS),
            self::text($stored['output_dir'] ?? null),
            self::text($stored['start_command'] ?? null),
            is_int($stored['port'] ?? null) ? $stored['port'] : null,
            self::text($stored['app_root'] ?? null),
            $workload,
            $workerServices,
        );
    }

    /**
     * As the host build serves a build that bears detection out, on the port that is published on.
     *
     * @param  array<string, mixed>  $decision
     */
    private function servedAsPredicted(array $decision, ProjectContext $context): self
    {
        $appRoot = AppRoot::relative($decision);
        $appDir = $appRoot === '' ? $context->projectDir : rtrim($context->projectDir, '/').'/'.$appRoot;
        $predicted = ServeOverride::predictedPlan(ServeResolvers::forDecision($decision), $decision, $appDir);

        return $this->withServing($predicted, $predicted->applyTo($decision), $predicted->port($decision));
    }

    /** @param  array<string, mixed>  $changes  property => value */
    private function with(array $changes): self
    {
        $fields = array_merge(get_object_vars($this), $changes);
        if ($fields['workload'] === Workload::WORKER) {
            $fields = array_merge($fields, ['serveMode' => null, 'outputDir' => null, 'port' => null]);
        }

        return new self(...$fields);
    }

    /**
     * nginx serves a site generator's pages and a Next.js export as pages, anything else of its own as a single-page
     * app; a static strategy serves the checkout's files as they are.
     */
    private static function predictedServeMode(string $strategy, ?string $runtime): string
    {
        if (in_array($strategy, [Strategies::STATIC, Strategies::FALLBACK], true)) {
            return self::SERVE_STATIC;
        }
        if ($runtime !== PlatformManifest::RUNTIME_NGINX) {
            return self::SERVE_PROCESS;
        }

        return Strategies::isSiteGenerator($strategy) || $strategy === Strategies::NEXTJS ? self::SERVE_STATIC : self::SERVE_SPA;
    }

    private static function servedMode(ServePlan $plan): string
    {
        if (! $plan->isStatic()) {
            return self::SERVE_PROCESS;
        }

        return $plan->site === ServePlan::SITE_SPA ? self::SERVE_SPA : self::SERVE_STATIC;
    }

    /** @param  array<string, mixed>  $decision */
    private static function buildPathOf(array $decision, string $strategy, ?string $runtime): string
    {
        if ($strategy === Strategies::RAILPACK) {
            return self::BUILD_IMAGE;
        }
        $hostBuilt = DeployCompose::servedFromHostBuild($strategy, $runtime);
        if ($hostBuilt && self::text($decision['install_command'] ?? null) === null && self::text($decision['build_command'] ?? null) === null) {
            return self::BUILD_NONE;
        }
        if ($hostBuilt || $runtime === PlatformManifest::RUNTIME_PHP) {
            return self::BUILD_HOST;
        }

        return DeployCompose::skipBuild($strategy, $runtime) ? self::BUILD_NONE : self::BUILD_IMAGE;
    }

    /**
     * The manager the decision installs with, else the one the lockfiles name, as inspect reports it.
     *
     * @param  array<string, mixed>  $decision
     */
    private static function packageManagerOf(array $decision, ProjectContext $context): ?string
    {
        $declared = self::text($decision['package_manager'] ?? null);
        if ($declared !== null || ! $context->hasFile('package.json')) {
            return $declared;
        }

        return JsPackageManager::detectPackageManager($context->files, $context->package() ?? []);
    }

    /**
     * A compose project names no port of its own: it is routed to the one its compose file publishes, as the prepare
     * routes it.
     *
     * @param  array<string, mixed>  $decision
     */
    private static function composePort(array $decision, string $strategy, ProjectContext $context): ?int
    {
        $path = $decision['compose_path'] ?? null;
        if ($strategy !== Strategies::COMPOSE || ! is_string($path) || ! is_file($path)) {
            return null;
        }

        return DetectAppPort::detectPrimaryPort($path, EnvFile::variables((string) $context->contents('.env')));
    }

    /** @return list<string> */
    private static function candidateIds(ProjectContext $context): array
    {
        try {
            return array_map('strval', array_column(PlatformCandidates::forContext($context), 'id'));
        } catch (ManifestException) {
            return [];
        }
    }

    /** The folder served as files; a process is served by its command, whatever folder its build wrote. */
    private static function servedFolder(string $serveMode, mixed $value): ?string
    {
        return $serveMode === self::SERVE_PROCESS ? null : self::folder($value);
    }

    private static function folder(mixed $value): ?string
    {
        $folder = is_string($value) ? trim($value, " \t/") : '';

        return $folder === '' ? null : $folder;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
