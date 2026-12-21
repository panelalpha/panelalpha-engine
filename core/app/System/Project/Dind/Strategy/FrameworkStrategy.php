<?php

namespace App\System\Project\Dind\Strategy;

use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use App\Lib\Deploy\Platform\DockerfileBuilder;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Probes\NextExportConfig;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\SpaApiServe;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\StageScript;
use App\Lib\Deploy\Platform\Strategies;
use App\System;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\HostCompile;

/**
 * A framework a manifest recognised: host-compiled ({@see HostCompile}) and served from a stock image, or built
 * from a generated `panelalpha.Dockerfile`, a name the next detect pass does not take for the user's own.
 */
class FrameworkStrategy
{
    private DindProject $dind;

    /** What the serving side of a host build is written from once the build has run, {@see serveBuilt()}. */
    private ?HostBuiltServing $awaitingBuild = null;

    public function __construct(DindProject $dind)
    {
        $this->dind = $dind;
    }

    /**
     * The deploy phase goes into the env once here, as both compose-writing paths read it.
     *
     * @param  array<string, mixed>  $decision
     */
    public function apply(
        array $decision,
        string $projectDir,
        ?string $chown,
        ?AppConfig $appConfig = null
    ): void {
        $isNginx = ($decision['runtime'] ?? '') === PlatformManifest::RUNTIME_NGINX;
        $decision['env'] = array_merge(
            is_array($decision['env'] ?? null) ? $decision['env'] : [],
            $this->dind->strategy()->entrypoint()->deployPhaseEnvironment()
        );

        if ($isNginx || DeployCompose::isHostCompiled($decision)) {
            $this->awaitHostBuild($decision, $projectDir, $chown, $isNginx, $appConfig);

            return;
        }

        $this->applyGeneratedBuild($decision, $projectDir, $chown, $appConfig);
    }

    /**
     * nginx-static and standalone-Node recipes are compiled on the host and served from a stock image. How is decided
     * from what the build wrote ({@see serveBuilt()}); until then only the compose is written, from detection's prediction,
     * since the routing reads its port and the env its services before anything runs.
     *
     * @param  array<string, mixed>  $decision
     */
    private function awaitHostBuild(
        array $decision,
        string $projectDir,
        ?string $chown,
        bool $isNginx,
        ?AppConfig $appConfig
    ): void {
        $decision['image'] = $this->runtimeImage($decision, $projectDir, $isNginx);
        $serving = new HostBuiltServing(
            $decision,
            $this->stackDecision($decision, $projectDir),
            $projectDir,
            $chown,
            ServePlan::predictedPort($decision),
            $appConfig
        );
        $this->writeComposeFrom($serving->stack, $serving, $serving->port);
        $this->awaitingBuild = $serving;
    }

    /**
     * The serving side of the host build that just ran, for the build it made: nginx's config, the serve scripts, the
     * staged entrypoint a stock image runs as its command (or the recipe's migrate never runs), the compose on the port
     * what is served listens on with the env files a process loads, and the site routed there when that is not the port
     * predicted. Null keeps detection's prediction; with nothing prepared to serve (a restore starting what it copied),
     * nothing is written.
     */
    public function serveBuilt(?ServePlan $plan): void
    {
        $serving = $this->awaitingBuild;
        $this->awaitingBuild = null;
        if ($serving === null) {
            return;
        }
        $decision = $plan?->applyTo($serving->decision) ?? $serving->decision;
        $stack = $plan?->applyTo($serving->stack) ?? $serving->stack;
        $port = $plan?->port($serving->decision) ?? $serving->port;
        if (($decision['runtime'] ?? null) === PlatformManifest::RUNTIME_NGINX) {
            $this->writeStaticSiteConfig($decision, $plan, $serving);
        } elseif ($this->writeProcessFiles($decision, $serving)) {
            $stack['entrypoint'] = StageScript::FILENAME;
        }
        $this->writeComposeFrom($stack, $serving, $port);
        if (($decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NGINX) {
            $this->dind->environment()->createMissingComposeEnvFiles();
        }
        $this->dind->freezeDeploySnapshot(self::servedSnapshot($decision) + ['deploy_port' => $port]);
        if ($plan !== null) {
            DeployOutcome::of($this->dind->shell()->logger())?->served($plan, $decision, $port);
        }
        if ($port !== $serving->port) {
            $this->dind->networking()->detectAndCreateProxyRules($this->dind->userModel());
        }
    }

    /**
     * What the project list, the health checks and the next start read of how it is served: nginx needs no Node image,
     * and a static recipe's build that wrote a server runs as a mounted Node app.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function servedSnapshot(array $decision): array
    {
        $runtime = $decision['runtime'] ?? null;

        return ['deploy_runtime' => $runtime, 'deploy_strategy' => $decision['strategy'] ?? null]
            + ($runtime === PlatformManifest::RUNTIME_NGINX ? ['deploy_image' => null] : []);
    }

    /** @param  array<string, mixed>  $decision */
    private function writeStaticSiteConfig(array $decision, ?ServePlan $plan, HostBuiltServing $serving): void
    {
        $this->dind->system()->filesystem()->writeFileReplacingPath(
            $serving->projectDir.'/'.NginxConfig::FILENAME,
            $plan?->nginxConfig() ?? self::predictedSiteConfig($decision, $serving->projectDir),
            $serving->chown,
            '644'
        );
    }

    /**
     * The serve scripts and the staged entrypoint of a process; whether the entrypoint was written.
     *
     * @param  array<string, mixed>  $decision
     */
    private function writeProcessFiles(array $decision, HostBuiltServing $serving): bool
    {
        $system = $this->dind->system();
        if (DeployCompose::isStandaloneNodeOutput($decision)) {
            $this->writeStandaloneServe($system, $serving->projectDir, $serving->chown);
        }
        $spaApi = SpaApiServe::fromDecision($decision);
        if ($spaApi !== null) {
            $this->writeSpaApiServe($system, AppRoot::inside($serving->projectDir, $decision), $spaApi, $decision, $serving->chown);
        }

        return $this->dind->strategy()->entrypoint()->write($decision, $serving->projectDir, $serving->chown, [], $serving->appConfig);
    }

    /**
     * A Next.js export is a site of pages under its `basePath`, read from the next.config beside its output, and a site
     * generator's output one at the root; anything else on nginx is a single-page app.
     *
     * @param  array<string, mixed>  $decision
     */
    private static function predictedSiteConfig(array $decision, string $projectDir): string
    {
        $strategy = (string) ($decision['strategy'] ?? '');
        if (Strategies::isSiteGenerator($strategy)) {
            return NginxConfig::generatedSite();
        }
        if ($strategy !== Strategies::NEXTJS) {
            return NginxConfig::contents();
        }
        $parent = dirname(trim((string) ($decision['output_directory'] ?? 'out'), '/'));
        $config = NextExportConfig::read($parent === '.' ? $projectDir : rtrim($projectDir, '/').'/'.$parent);

        return NginxConfig::nextExport($config === null ? null : NextExportConfig::basePath($config));
    }

    /**
     * Only a Node project's image comes from its lockfile; a command runtime keeps its recipe's image,
     * which is also what the host compile used, apart from a Python one's shared base.
     *
     * @param  array<string, mixed>  $decision
     */
    private function runtimeImage(array $decision, string $projectDir, bool $isNginx): string
    {
        if ($isNginx || HostRunProject::isNode($decision['strategy'] ?? null)) {
            return $this->nodeImage($decision, $projectDir);
        }

        return PythonBase::imageFor(
            $this->dind,
            $projectDir,
            (string) ($decision['image'] ?? '')
        );
    }

    /**
     * The interpreter the lockfile named, read where the host compile read (a host-run project's app_root):
     * a tree installed by one runtime and imported by another fails on packages only the first resolves.
     *
     * @param  array<string, mixed>  $decision
     */
    private function nodeImage(array $decision, string $projectDir): string
    {
        $appDir = DeployCompose::isHostRunProject($decision) ? AppRoot::path($projectDir, $decision) : $projectDir;
        $files = ProjectContext::listRootFiles($appDir);
        $package = ProjectContext::readPackageJson($appDir) ?? [];

        return HostNodeBuild::runtimeImage(
            JsPackageManager::detectPackageManager($files, $package),
            Images::nodeImage($appDir, $package)
        );
    }

    /** Only a bundled server needs the probe script; a mounted project starts from its own `package.json`. */
    private function writeStandaloneServe(System $system, string $projectDir, ?string $chown): void
    {
        $system->filesystem()->writeFileReplacingPath(
            $projectDir.'/'.StandaloneNodeServe::FILENAME,
            StandaloneNodeServe::script(),
            $chown,
            '644'
        );
    }

    /**
     * Into the app root, which the app service mounts at /app.
     *
     * @param  array{server: string, api_prefixes: list<string>}  $spaApi
     * @param  array<string, mixed>  $decision
     */
    private function writeSpaApiServe(System $system, string $appDir, array $spaApi, array $decision, ?string $chown): void
    {
        $system->filesystem()->writeFileReplacingPath(
            $appDir.'/'.SpaApiServe::FILENAME,
            SpaApiServe::script($spaApi['server'], $spaApi['api_prefixes'], (string) ($decision['output_directory'] ?? 'dist')),
            $chown,
            '644'
        );
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function applyGeneratedBuild(
        array $decision,
        string $projectDir,
        ?string $chown,
        ?AppConfig $appConfig
    ): void {
        $system = $this->dind->system();
        $files = ProjectContext::listRootFiles($projectDir);

        $this->dind->strategy()->entrypoint()->write($decision, $projectDir, $chown, [], $appConfig);
        $system->filesystem()->writeFileReplacingPath(
            $projectDir.'/'.DockerfileBuilder::FILENAME,
            DockerfileBuilder::generate($decision, $files, $projectDir),
            $chown,
            '644'
        );
        $this->dind->strategy()->contextIgnore()
            ->write($projectDir, DockerfileBuilder::FILENAME, true, $chown);

        $this->writeCompose($decision, $projectDir, $chown, (int) ($decision['port_hint'] ?? ServePlan::NODE_PORT));
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function writeCompose(array $decision, string $projectDir, ?string $chown, int $port): void
    {
        $this->dind->composeWriter()->writeGeneratedCompose(
            $projectDir,
            DeployCompose::framework($this->stackDecision($decision, $projectDir), $port, $this->dind->publicAppUrl()),
            $chown
        );
    }

    /** @param  array<string, mixed>  $stack  {@see stackDecision()} */
    private function writeComposeFrom(array $stack, HostBuiltServing $serving, int $port): void
    {
        $this->dind->composeWriter()->writeGeneratedCompose(
            $serving->projectDir,
            DeployCompose::framework($stack, $port, $this->dind->publicAppUrl()),
            $serving->chown
        );
    }

    /**
     * The decision with the project's sidecars, its database and the account's env layered in, which the compose is
     * rendered from; worked out once, as the database is provisioned here.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function stackDecision(array $decision, string $projectDir): array
    {
        $strategy = $this->dind->strategy();
        $sidecars = $strategy->sidecars()->runtimeSidecarsFromProject($projectDir);
        $database = $strategy->database()->forService($decision, $sidecars['services']);
        $decision = $this->withDatabase($decision, $database);
        $decision = $strategy->sidecars()->mergeRuntimeSidecars($decision, $sidecars);

        return $strategy->composeDecision($strategy->withPathPrefixKeys($decision, $projectDir));
    }

    /**
     * A manifest's `database: mysql`, its DB_* under the manifest's own env so a recipe's own spelling wins.
     *
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $database
     * @return array<string, mixed>
     */
    private function withDatabase(array $decision, array $database): array
    {
        if ($database !== []) {
            $decision['env'] = array_merge($database['env'] ?? [], is_array($decision['env'] ?? null) ? $decision['env'] : []);
            if (isset($database['extra_hosts'])) {
                $decision['extra_hosts'] = $database['extra_hosts'];
            }
        }

        return $decision;
    }
}
