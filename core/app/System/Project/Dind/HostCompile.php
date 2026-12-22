<?php

namespace App\System\Project\Dind;

use App\Exceptions\BuildFailedAfterInstallException;
use App\Exceptions\DeployCancelledException;
use App\Lib\Deploy\CacheManager\BuiltImage;
use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\FailureOutput;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Dind\DindEngine;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Dind\HostBuildSlot;
use App\Lib\Deploy\Engine\BuildMemory;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Engine\HostBuilder;
use App\Lib\Deploy\EnvFile;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\ManifestPath;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Probes\AstroPages;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Platform\Runtime\GoEmbeddedFrontends;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\JavaNodeTooling;
use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use App\Lib\Deploy\Platform\Runtime\JdkRefusal;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\MissingBuildTool;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\Php\ComposerStaleLock;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Runtime\PhpRuntime;
use App\Lib\Deploy\Platform\Runtime\Python\BuildTooling;
use App\Lib\Deploy\Platform\Runtime\Requirement;
use App\Lib\Deploy\Platform\Runtime\Ruby\RubyApp;
use App\Lib\Deploy\Platform\Runtime\Ruby\SystemPackages;
use App\Lib\Deploy\Platform\Runtime\RubyRuntime;
use App\Lib\Deploy\Platform\Runtime\RustBuildTools;
use App\Lib\Deploy\Platform\Runtime\RustRuntime;
use App\Lib\Deploy\Platform\Runtime\RustRuntimeLibraries;
use App\Lib\Deploy\Platform\Runtime\SiteGeneratorBuild;
use App\Lib\Deploy\Platform\Runtime\StaleLockfile;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\Runtime\StaticOutputReport;
use App\Lib\Deploy\Platform\Runtime\ViteOwnUrlEnv;
use App\Lib\Deploy\Platform\Runtime\YarnPath;
use App\Lib\Deploy\Platform\Serve\BuildOutput;
use App\Lib\Deploy\Platform\Serve\GenericServe;
use App\Lib\Deploy\Platform\Serve\NodeProcessServe;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\Serve\ServeResolver;
use App\Lib\Deploy\Platform\Serve\ServeResolvers;
use App\Lib\Deploy\Platform\Serve\TreeListing;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Deploy\Platform\WorkspaceBuild;
use App\Lib\Deploy\Platform\WorkspaceDocsSite;
use App\System\Privileged;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Source\GitRepository;
use App\System\Project\Dind\Strategy\PythonBase;
use Symfony\Component\Process\Process;

/**
 * Build a project on the host's Docker instead of inside the account: a throwaway container bind-mounts
 * ~/project and writes the output back, for the account's DinD to serve with a stock image.
 */
class HostCompile
{
    /** Magento's cold-cache `composer install` has been measured past 20 minutes. */
    private const PHP_BUILD_TIMEOUT_SECONDS = 2400;

    /** What {@see HostNodeBuild::nodeInstallCommand()} installs a bun project with on Node. */
    private const NODE_RETRY_PACKAGE_MANAGER = 'npm';

    /** {@see GenericServe::missingIndexMessage()} alone, without the folders a build wrote index.html in. */
    private const MISSING_INDEX = '#^Static build finished but (\S+)/index\.html is missing$#';

    private const COMPOSER_INSTALL_TIMEOUT_SECONDS = 1800;

    private const NODE_BUILD_TIMEOUT_SECONDS = 3600;

    private DindProject $project;

    /** The deploy and figure last announced, so each is said once per deploy. */
    private ?string $memoryAnnouncedIn = null;

    /** @var array<string, true> build images put into the account this deploy */
    private array $inAccount = [];

    /** The Yarn release path already reported as not followed this deploy. */
    private ?string $reportedYarnPath = null;

    /** Whether {@see prepareCache()} made the project cache ready for the builds that follow. */
    private bool $cacheReady = false;

    public function __construct(DindProject $project)
    {
        $this->project = $project;
    }

    private function hostBuilder(): HostBuilder
    {
        $builder = $this->project->engine()->hostBuilder();
        if (! $builder instanceof DindHostBuilder) {
            return $builder;
        }
        $builder = $builder->withinAccountMemory($this->project->userModel()->effectiveMemoryLimit());

        return $this->cacheReady ? $builder : $builder->withoutProjectCache();
    }

    /**
     * Compile a recipe whose output a stock image serves from the account's directory (nginx static,
     * standalone Nitro, a host-run project, built in its app_root), since nothing downstream builds it,
     * then decide from what it wrote how it is served. Null when there was nothing to compile.
     */
    public function run(): ?ServePlan
    {
        $projectDir = $this->project->userAppDirPath();
        $decision = $this->detectDecision($projectDir);
        $isNginx = ($decision['runtime'] ?? '') === PlatformManifest::RUNTIME_NGINX;
        $isNitro = DeployCompose::isStandaloneNodeOutput($decision);
        $isMounted = DeployCompose::isHostRunProject($decision);
        $install = trim((string) ($decision['install_command'] ?? ''));
        $build = trim((string) ($decision['build_command'] ?? ''));
        if ((! $isNginx && ! $isNitro && ! $isMounted) || ($install === '' && $build === '')) {
            return null;
        }

        $logger = $this->project->shell()->logger();
        $logger?->info(
            $isNginx ? 'Compiling static assets on host' : 'Compiling application on host'
        );
        $cached = $this->prepareCache();

        $siteImage = SiteGeneratorBuild::image($decision);
        $isNode = ($isNginx && $siteImage === null) || $isNitro || HostRunProject::isNode($decision['strategy'] ?? null);
        $appRoot = $isMounted || $isNginx ? AppRoot::relative($decision) : '';
        $compileRoot = WorkspaceDocsSite::installsWorkspace($decision) ? '' : $appRoot;
        $appDir = self::mountedAppDir($projectDir, $appRoot);
        $shipsNodeModules = $isNitro || $isMounted
            || ($isNginx && $siteImage === null && (ServeOverride::servesAServer($decision) || NodeProcessServe::mayBeServer($appDir)));
        $resolver = ServeResolvers::forDecision($decision);
        $before = $this->resetOutput($projectDir, $appDir, $build === '' ? [] : $this->outputFolders($resolver, $decision, $appDir, $appRoot));
        $image = $siteImage !== null
            ? $this->compileSite($decision, $siteImage, $install, $build, $appRoot)
            : $this->compileIn(
                $logger, $decision, $projectDir, self::mountedAppDir($projectDir, $compileRoot), $compileRoot, $install, $build, $isNode, $shipsNodeModules, $cached
            );
        if (($decision['strategy'] ?? null) === Strategies::RUST) {
            $this->bundleRustRuntimeLibraries($projectDir, $image, trim((string) ($decision['image'] ?? '')));
        }

        $output = new BuildOutput($projectDir, $appRoot, $before, $decision, fn (): array => $this->nitroOutputs($appDir));
        try {
            $plan = ServeOverride::finalPlan($resolver, $output);
        } catch (\Exception $e) {
            $this->reportMissingStaticIndex($output, $e->getMessage());
            throw $e;
        }
        $runsMounted = $isMounted || ($isNginx && ! $plan->isStatic());
        if ($runsMounted && $isNode && ! $plan->isStatic()) {
            $this->assertNodeModules($appDir);
        }
        $this->chownCompiled($projectDir, $this->servedDirectories($plan, $decision, $appRoot, $runsMounted, $isNitro, $isNode));
        $logger?->ok($isNginx ? 'Static assets compiled' : 'Application compiled');
        $logger?->info($plan->describe($decision));

        return $plan;
    }

    /**
     * What the recipe reads the build from and the folders the project points it at, those only where git tracks nothing.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, list<string>>
     */
    private function outputFolders(ServeResolver $resolver, array $decision, string $appDir, string $appRoot): array
    {
        $setting = $this->project->userModel()->getDetails()[ServeOverride::OUTPUT_KEY] ?? null;
        $configured = new ConfiguredOutput($this->trackedAmong(...));

        return $configured->foldersToClean($resolver->outputFolders($decision, $appDir), is_string($setting) ? $setting : null, $appDir, $appRoot);
    }

    /**
     * @param  list<string>  $paths  relative to the checkout
     * @return ?list<string> the ones git tracks; null without a repository or when git fails
     */
    private function trackedAmong(array $paths): ?array
    {
        $git = new GitRepository($this->project);
        try {
            return $git->hasRepository() ? $git->trackedAmong($paths) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * {@see BuildOutputReset}, then the listing what the build writes is told apart from.
     *
     * @param  array<string, list<string>>  $folders
     */
    private function resetOutput(string $projectDir, string $appDir, array $folders): TreeListing
    {
        $model = $this->project->userModel();
        $reset = new BuildOutputReset($this->project->system(), $this->project->shell()->logger());
        if ($model->getUid() !== null && $model->getGid() !== null) {
            $reset->handBack($projectDir, $model->getUid(), $model->getGid());
        }
        $reset->removeOutput($appDir, $folders);

        return TreeListing::of($appDir);
    }

    /**
     * The image the compile runs in, after the sources it needs are prepared.
     *
     * @param  array<string, mixed>  $decision
     */
    private function compileIn(
        ?DeployLogger $logger,
        array $decision,
        string $projectDir,
        string $appDir,
        string $appRoot,
        string $install,
        string $build,
        bool $isNode,
        bool $shipsNodeModules,
        bool $cached
    ): string {
        $nodeImage = Images::nodeImage($appDir);
        $image = $this->compileImage($decision, $projectDir, $appDir, $install, $nodeImage, $isNode, $shipsNodeModules);
        $decision = $this->withOwnAddressBuildEnv($logger, $decision, $appDir);
        $image = $this->withNodeToolchain($image, $appDir);
        $mayRetryOnNode = $isNode && ! $shipsNodeModules && $image !== $nodeImage;
        if (($decision['strategy'] ?? null) === Strategies::GO) {
            $this->buildGoEmbeddedFrontends($projectDir, $cached);
        }
        $this->compileWithFallbacks(
            $logger,
            $decision,
            $projectDir,
            $image,
            $nodeImage,
            $install,
            $build,
            ! $shipsNodeModules && $cached && ! WorkspaceDocsSite::installsWorkspace($decision),
            $isNode,
            $appRoot,
            $mayRetryOnNode
        );

        return $image;
    }

    /**
     * A site generator's build in its own image, {@see SiteGeneratorBuild}: no Node install, no fallbacks to retry.
     *
     * @param  array<string, mixed>  $decision
     */
    private function compileSite(array $decision, string $image, string $install, string $build, string $appRoot): string
    {
        $account = $this->project->engineAccount();
        $env = is_array($decision['env'] ?? null) ? $decision['env'] : [];
        $image = $this->accountImage($image);
        $process = $this->runHostBuild(
            static fn (HostBuilder $builder): array => $builder->siteBuildArgv($account, $image, $install, $build, $env, $appRoot),
            self::NODE_BUILD_TIMEOUT_SECONDS
        );
        if (! $process->isSuccessful()) {
            throw $this->hostBuildFailure($process, 'Host site build failed');
        }

        return $image;
    }

    /**
     * {@see ViteOwnUrlEnv} for a Node server's frontend.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function withOwnAddressBuildEnv(?DeployLogger $logger, array $decision, string $appDir): array
    {
        if (($decision['runtime'] ?? null) !== PlatformManifest::RUNTIME_NODE) {
            return $decision;
        }
        $env = is_array($decision['env'] ?? null) ? $decision['env'] : [];
        $set = ViteOwnUrlEnv::values($appDir, $this->project->publicAppUrl(), $env + $this->buildDotEnv($appDir));
        if ($set === []) {
            return $decision;
        }
        $logger?->info('Building the frontend against this app\'s own address instead of localhost: '.implode(', ', array_keys($set)));
        $decision['env'] = $set + $env;

        return $decision;
    }

    /**
     * The files Vite reads in a production build.
     *
     * @return array<string, string>
     */
    private function buildDotEnv(string $appDir): array
    {
        $fs = $this->project->system()->filesystem();
        $values = [];
        foreach (['.env', '.env.production'] as $name) {
            $path = $appDir.'/'.$name;
            if (! $fs->fileExists($path)) {
                continue;
            }
            foreach (EnvFile::parse((string) $fs->fileGetContents($path)) as $row) {
                if (is_string($row['key'] ?? null) && $row['key'] !== '') {
                    $values[$row['key']] = (string) ($row['value'] ?? '');
                }
            }
        }

        return $values;
    }

    /**
     * Detect again with the request's stage overrides: they live on the plan, and a host-compiled recipe
     * has no Dockerfile that would run them.
     *
     * @return array<string, mixed>
     */
    private function detectDecision(string $projectDir): array
    {
        $decision = DetectProjectStrategy::detect(
            $projectDir,
            $this->project->userModel()->getGitRepo(),
            app(RecipeChoiceContext::class)->get()
        );
        $plan = app(DeployPlanContext::class)->get();
        $decision = ServeOverride::withSettingsOf($this->project->userModel(), $decision);

        return $plan === null ? $decision : $plan->applyToDecision($decision);
    }

    /**
     * A command runtime compiles in the image it runs in, so a venv or binary built here works there; Node
     * in its runtime image when node_modules ships with the app, else in the compiler image.
     *
     * @param  array<string, mixed>  $decision
     */
    private function compileImage(
        array $decision,
        string $projectDir,
        string $appDir,
        string $install,
        string $nodeImage,
        bool $isNode,
        bool $shipsNodeModules
    ): string {
        if (! $isNode) {
            return $this->commandRuntimeImage($decision, $projectDir) ?: $nodeImage;
        }
        if ($shipsNodeModules) {
            return HostNodeBuild::runtimeImage($this->projectPackageManager($appDir), $nodeImage);
        }

        return HostNodeBuild::compilerImage($install, $nodeImage, $this->projectPackageManager($appDir));
    }

    /**
     * Compile, again on another JDK when the build refuses this one, in the Debian Go image when a Go build needs cgo,
     * and a failed bun compile on Node when $mayRetryOnNode, never where node_modules ships: that would leave bun-only
     * packages for Node.
     *
     * @param  array<string, mixed>  $decision
     */
    private function compileWithFallbacks(
        ?DeployLogger $logger,
        array $decision,
        string $projectDir,
        string $image,
        string $nodeImage,
        string $install,
        string $build,
        bool $isolateNodeModules,
        bool $isNode,
        string $appRoot,
        bool $mayRetryOnNode
    ): void {
        [$installCmd, $buildCmd] = self::commandsForImage($image, $install, $build);
        $recipeEnv = is_array($decision['env'] ?? null) ? $decision['env'] : [];
        try {
            $this->runContainer($projectDir, $image, $installCmd, $buildCmd, $recipeEnv, $isolateNodeModules, $isNode, $appRoot);
        } catch (\Exception $e) {
            $jdkImage = $e instanceof DeployCancelledException ? null : self::retryJdkImage($decision, $e->getMessage());
            $cgoImage = $e instanceof DeployCancelledException ? null : self::retryCgoImage($decision, $image, $e->getMessage());
            $unfrozen = $isNode ? self::unfrozenInstallAfter($e, $installCmd) : null;
            $toolchainImage = $isNode ? $this->toolchainImageAfter($e, $image) : null;
            if ($jdkImage !== null) {
                $this->compileOnOtherJdk($decision, $projectDir, $jdkImage, $installCmd, $buildCmd, $recipeEnv, $appRoot);
            } elseif ($cgoImage !== null) {
                $this->compileWithCgo($decision, $e, $projectDir, $image, $cgoImage, $installCmd, $buildCmd, $recipeEnv, $appRoot);
            } elseif ($unfrozen !== null) {
                $this->compileWithoutFrozenLockfile($logger, $projectDir, $image, $installCmd, $buildCmd, $recipeEnv, $isolateNodeModules, $appRoot);
            } elseif ($toolchainImage !== null) {
                $this->compileWithToolchain($logger, $e, $projectDir, $toolchainImage, $installCmd, $buildCmd, $recipeEnv, $isolateNodeModules, $appRoot);
            } elseif (! $mayRetryOnNode) {
                throw $e;
            } else {
                $this->retryOnNode($logger, $e, $projectDir, $nodeImage, $install, $build, $recipeEnv, $isolateNodeModules);
            }
        }
    }

    /**
     * The install without its lockfile freeze when the frozen one refused a lockfile package.json has moved past; a build
     * script's own `npm ci` refusing after the install finished is not the install's.
     */
    private static function unfrozenInstallAfter(\Exception $failure, string $install): ?string
    {
        if ($failure instanceof DeployCancelledException || $failure instanceof BuildFailedAfterInstallException
            || ! StaleLockfile::refusedBy($failure->getMessage())
        ) {
            return null;
        }

        return StaleLockfile::unfrozen($install);
    }

    /**
     * $install again without its freeze, each unfrozen step keeping the checkout's lockfiles.
     *
     * @param  array<string, mixed>  $env
     */
    private function compileWithoutFrozenLockfile(
        ?DeployLogger $logger,
        string $projectDir,
        string $image,
        string $install,
        string $build,
        array $env,
        bool $isolateNodeModules,
        string $appRoot = ''
    ): void {
        $unfrozen = (string) StaleLockfile::unfrozen($install);
        $logger?->warn('The lockfile does not match package.json, so the frozen install refused it; installing from package.json instead: '.$unfrozen);
        $this->runContainer($projectDir, $image, (string) StaleLockfile::unfrozenScript($install), $build, $env, $isolateNodeModules, true, $appRoot);
    }

    /**
     * The full image of a slim $image whose compile died on a program only the full one carries; for the bun
     * image, which has no full variant, the bun image with that program installed (bldrs-ai/Share's version
     * stamp runs `git rev-parse`), on top of the node-gyp toolchain when $image already carried it.
     */
    private function toolchainImageAfter(\Exception $failure, string $image): ?string
    {
        if ($failure instanceof DeployCancelledException) {
            return null;
        }
        $tool = MissingBuildTool::in($failure->getMessage());
        if ($tool === null) {
            return null;
        }
        if (HostNodeBuild::isBunImage($image)) {
            $packages = trim($image) === HostNodeBuild::BUN_IMAGE ? [] : HostNodeBuild::TOOLCHAIN_PACKAGES;
            $packages[] = MissingBuildTool::aptPackage($tool);
            $tools = $this->project->innerDocker()->bases()
                ->ensureNodeBuildTools(HostNodeBuild::BUN_IMAGE, array_values(array_unique($packages)));

            return $tools === $image ? null : $tools;
        }
        $toolchain = NodeRuntime::toolchainImage($image);

        return $toolchain === $image ? null : $toolchain;
    }

    /**
     * @param  array<string, mixed>  $env
     */
    private function compileWithToolchain(
        ?DeployLogger $logger,
        \Exception $failure,
        string $projectDir,
        string $image,
        string $install,
        string $build,
        array $env,
        bool $isolateNodeModules,
        string $appRoot = ''
    ): void {
        $logger?->info('The build ran '.MissingBuildTool::in($failure->getMessage()).', which its image lacks; compiling again in '.$image);
        $this->runContainer($projectDir, $image, $install, $build, $env, $isolateNodeModules, true, $appRoot);
    }

    /**
     * The bun image with the node-gyp toolchain baked in, when this project's install compiles something: the host
     * compile container runs as the account's uid and cannot apt-get the toolchain, and `oven/bun` publishes no
     * variant that carries it. The derived image is the same base, so the tree it installs still runs where it was
     * built.
     */
    private function withNodeToolchain(string $image, string $projectDir): string
    {
        if (! HostNodeBuild::needsBuildToolchain($image, $projectDir)) {
            return $image;
        }

        return $this->project->innerDocker()->bases()
            ->ensureNodeBuildTools($image, HostNodeBuild::TOOLCHAIN_PACKAGES) ?? $image;
    }

    /**
     * The install and build commands to run in $image: their bun forms in the bun image.
     *
     * @return array{string, string}
     */
    private static function commandsForImage(string $image, string $install, string $build): array
    {
        if (! HostNodeBuild::isBunImage($image)) {
            return [$install, $build];
        }

        return [HostNodeBuild::bunInstallCommand($install), HostNodeBuild::bunBuildCommand($build)];
    }

    /**
     * Retry a failed bun compile in the Node image with the commands' Node forms: a bun project's own
     * `bun install` fails there with `bun: not found`. Where the package's scripts call bun themselves the
     * retry can only fail that way, so the bun failure is the one reported.
     *
     * A retry that never got the install through resolved the tree without the project's bun lockfile, so its error
     * says nothing about the project: the bun failure stays the deploy's cause and the retry's goes to the log.
     *
     * @param  array<string, mixed>  $env
     */
    private function retryOnNode(
        ?DeployLogger $logger,
        \Exception $failure,
        string $projectDir,
        string $nodeImage,
        string $install,
        string $build,
        array $env,
        bool $isolateNodeModules,
        string $appRoot = ''
    ): void {
        $nodeBuild = HostNodeBuild::nodeBuildCommand($build);
        $package = $this->packageJson($projectDir, $appRoot);
        if ($package !== null && JsPackageManager::scriptsCallBun($package, $nodeBuild)) {
            $logger?->info('Bun compile failed; not retrying with Node, the build script runs bun itself');
            throw $failure;
        }
        $logger?->info('Bun compile failed, retrying with Node: '.self::firstLine($failure->getMessage()));
        if (HostNodeBuild::usesBun($install)) {
            DeployOutcome::of($logger)?->installedWith(self::NODE_RETRY_PACKAGE_MANAGER);
        }
        try {
            $this->runContainer(
                $projectDir,
                $nodeImage,
                HostNodeBuild::nodeInstallCommand($install),
                $nodeBuild,
                $env,
                $isolateNodeModules,
                true,
                $appRoot
            );
        } catch (DeployCancelledException|BuildFailedAfterInstallException $own) {
            throw $own;
        } catch (\Exception $retryFailure) {
            $logger?->info('The Node retry failed too: '.$retryFailure->getMessage());

            throw $failure;
        }
    }

    /** The failure's own headline: the message is the output region the explainer reads, and can be many lines. */
    private static function firstLine(string $message): string
    {
        $line = strtok($message, "\n");

        return $line === false ? $message : $line;
    }

    /**
     * What the account is given of the build, relative to the checkout: the folder served; a host-run project's whole
     * mount, which it writes to at runtime; with node_modules where it ships.
     *
     * @param  array<string, mixed>  $decision
     * @return list<string>
     */
    private function servedDirectories(ServePlan $plan, array $decision, string $appRoot, bool $isMounted, bool $isNitro, bool $isNode): array
    {
        $nodeModules = BuildOutput::under($appRoot, 'node_modules');
        if ($isMounted && ! $isNode) {
            return [$appRoot === '' ? '.' : $appRoot];
        }
        if ($isNitro && ! $plan->isStatic()) {
            return [...StandaloneNodeServe::volumeSources(StandaloneNodeServe::outputPrefix($plan->root)), $nodeModules];
        }
        $served = $plan->root ?? BuildOutput::under($appRoot, NodeRuntime::safeOutputDir($decision['output_directory'] ?? null));

        return $isMounted || $isNitro ? [$served, $nodeModules] : [$served];
    }

    /** @param  list<string>  $dirs  relative to the checkout */
    private function chownCompiled(string $projectDir, array $dirs): void
    {
        $chown = $this->project->userModel()->getChownString();
        if (! is_string($chown) || $chown === '') {
            return;
        }
        $system = $this->project->system();
        foreach (self::compiledInside($projectDir, $dirs) as $path) {
            if ($system->filesystem()->directoryExists($path)) {
                $system->exec(Privileged::files()->changeOwnerRecursively($chown, $path), [], 60);
            }
        }
    }

    /**
     * The compiled directories a root chown may follow: the build wrote them, so one may be a link out of the checkout.
     *
     * @param  list<string>  $dirs  relative to the checkout
     * @return list<string>
     */
    private static function compiledInside(string $projectDir, array $dirs): array
    {
        $paths = [];
        foreach (array_unique($dirs) as $dir) {
            $path = ManifestPath::resolve($projectDir, $dir);
            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * The directory a host-run project builds in, refused outside the checkout since the host chown follows
     * a symlink; the stat cache is cleared, as the queue worker may hold it from before a link was swapped in.
     */
    private static function mountedAppDir(string $projectDir, string $appRoot): string
    {
        if ($appRoot === '') {
            return $projectDir;
        }
        $dir = ManifestPath::resolve($projectDir, $appRoot);
        if ($dir === null || $dir === rtrim($projectDir, '/') || ! is_dir($dir)) {
            throw new \Exception("app_root '{$appRoot}' is not a directory inside the project");
        }

        return $dir;
    }

    /**
     * A PHP app's package.json build on the host, after Composer, so the inner build skips the Node stage;
     * in `$appRoot` when its package.json has a build script, else at the checkout root.
     *
     * @param  array<string, true>  $files
     * @param  string|false|null  $frontendBuild  the manifest's `frontend_build`: false skips the pass, a
     *                                            command replaces the `build` script, even absent, null keeps the rule
     */
    public function runForPhp(
        string $projectDir,
        array $files,
        string $appRoot = '',
        string|false|null $frontendBuild = null,
        ?string $phpImage = null
    ): bool {
        $appRoot = AppRoot::relative(['app_root' => $appRoot]);
        $appDir = AppRoot::inside($projectDir, ['app_root' => $appRoot]);
        $logger = $this->project->shell()->logger();
        if ($frontendBuild === false) {
            $logger?->info('Frontend build turned off by the recipe (frontend_build: false)');

            return false;
        }
        $declared = is_string($frontendBuild) && trim($frontendBuild) !== '' ? trim($frontendBuild) : null;

        $frontend = $this->frontendPackage($projectDir, $appRoot, $declared);
        if ($frontend === null) {
            if ($declared !== null) {
                throw new \Exception('The recipe sets frontend_build, but the project has no package.json to run it against');
            }

            return false;
        }
        $this->compileFrontend($logger, $projectDir, $appDir, $appRoot, $files, $frontend, $declared, $phpImage);

        return true;
    }

    /**
     * @param  array<string, true>  $files
     * @param  array{package: array<string, mixed>, root: string, workspace: bool}  $frontend
     */
    private function compileFrontend(
        ?DeployLogger $logger,
        string $projectDir,
        string $appDir,
        string $appRoot,
        array $files,
        array $frontend,
        ?string $declared,
        ?string $phpImage
    ): void {
        $buildDir = $frontend['root'] === '' ? $projectDir : $appDir;
        if ($frontend['root'] !== '') {
            $files = ProjectContext::listRootFiles($buildDir);
        }

        $logger?->info('Compiling frontend assets on host');
        $cached = $this->prepareCache();
        if ($this->composerStillNeeded($projectDir, $appRoot, $appDir)) {
            $this->runComposer($appRoot);
        }
        $this->buildFrontend($logger, $projectDir, $buildDir, $files, $frontend, $declared, $phpImage, $cached);

        $logger?->ok('Frontend assets compiled on host');
    }

    /**
     * The package.json to build from: one with a build script (any, with the recipe's own command) in the
     * app_root or the checkout root, else a JS workspace root whose packages carry the build.
     *
     * @return ?array{package: array<string, mixed>, root: string, workspace: bool}
     */
    private function frontendPackage(string $projectDir, string $appRoot, ?string $declared): ?array
    {
        foreach (array_unique([$appRoot, '']) as $candidate) {
            $package = $declared === null
                ? $this->packageWithBuild($projectDir, $candidate)
                : $this->packageJson($projectDir, $candidate);
            if ($package !== null) {
                return ['package' => $package, 'root' => $candidate, 'workspace' => false];
            }
        }

        return $declared === null ? $this->workspacePackage($projectDir, $appRoot) : null;
    }

    /**
     * A workspace root whose build is a workspace's own `build` script (Firefly III's root declares only `workspaces`).
     *
     * @return ?array{package: array<string, mixed>, root: string, workspace: bool}
     */
    private function workspacePackage(string $projectDir, string $appRoot): ?array
    {
        foreach (array_unique([$appRoot, '']) as $candidate) {
            $root = $this->packageJson($projectDir, $candidate);
            if ($root === null) {
                continue;
            }
            $prefix = self::subtreePrefix($candidate);
            $pnpmWorkspace = $this->project->projectTree()
                ->readIn($projectDir, $prefix.'pnpm-workspace.yaml') !== null;
            if (! JsPackageManager::isJsWorkspace($root, $pnpmWorkspace ? ['pnpm-workspace.yaml' => true] : [])) {
                continue;
            }
            if (! $this->workspaceBuildsSomething($projectDir, $prefix, $root, $pnpmWorkspace)) {
                continue;
            }

            return ['package' => $root, 'root' => $candidate, 'workspace' => true];
        }

        return null;
    }

    /**
     * Whether running `build` across the members can do anything at all: `npm run build --workspaces` fails hard
     * when every glob matches nothing, and builds nothing when no member declares `build` (afterlogic/aurora-files,
     * whose only member is installed by Composer). Globs and pnpm's own member list are not resolved here: those
     * are assumed to build.
     *
     * @param  array<string, mixed>  $root  the workspace root package.json, decoded
     */
    private function workspaceBuildsSomething(string $projectDir, string $prefix, array $root, bool $pnpmWorkspace): bool
    {
        $declared = JsPackageManager::workspaces($root);
        if ($declared === []) {
            return $pnpmWorkspace;
        }

        foreach ($declared as $workspace) {
            if (str_contains($workspace, '*')) {
                return true;
            }
            $member = $this->packageJson($projectDir, $prefix.$workspace);
            $scripts = is_array($member['scripts'] ?? null) ? $member['scripts'] : [];
            if (is_string($scripts['build'] ?? null) && trim($scripts['build']) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the frontend pass runs Composer: only with a composer.json and no autoloader in its
     * `vendor-dir` yet, since the PHP strategy's own pass normally ran first in the runtime image.
     */
    private function composerStillNeeded(string $projectDir, string $appRoot, string $appDir): bool
    {
        $composerJson = $this->project->projectTree()->readIn($projectDir, self::subtreePrefix($appRoot).'composer.json');

        return $composerJson !== null
            && ! $this->project->system()->filesystem()->fileExists(
                $appDir.'/'.self::vendorDir($composerJson).'/autoload.php'
            );
    }

    /**
     * Install with the engine's command (cache, lockfile, image) and build with the recipe's
     * `frontend_build` or the package's script, on a cache hit too.
     *
     * @param  array<string, true>  $files
     * @param  array{package: array<string, mixed>, root: string, workspace: bool}  $frontend
     */
    private function buildFrontend(
        ?DeployLogger $logger,
        string $projectDir,
        string $buildDir,
        array $files,
        array $frontend,
        ?string $declared,
        ?string $phpImage,
        bool $cached
    ): void {
        $package = $frontend['package'];
        $pm = JsPackageManager::detectPackageManager($files, $package);
        $install = JsPackageManager::installCommand($pm, $files, $package, $buildDir);
        $build = $declared ?? ($frontend['workspace']
            ? $this->workspaceBuild($logger, $buildDir, $pm)
            : JsPackageManager::scriptCommand($pm, 'build'));
        $nodeImage = Images::nodeImage($buildDir, $package);
        $image = $this->frontendImage($install, $nodeImage, $pm, $phpImage, $package, $build, $buildDir);
        $image = $this->withNodeToolchain($image, $buildDir);
        [$installCmd, $buildCmd] = self::commandsForImage($image, $install, $build);
        $recipeEnv = ['NODE_ENV' => 'development'];

        try {
            $this->runContainer($projectDir, $image, $installCmd, $buildCmd, $recipeEnv, $cached, true, $frontend['root']);
        } catch (\Exception $e) {
            $unfrozen = self::unfrozenInstallAfter($e, $installCmd);
            $toolchainImage = $this->toolchainImageAfter($e, $image);
            if ($unfrozen !== null) {
                $this->compileWithoutFrozenLockfile($logger, $projectDir, $image, $installCmd, $buildCmd, $recipeEnv, $cached, $frontend['root']);
            } elseif ($toolchainImage !== null) {
                $this->compileWithToolchain($logger, $e, $projectDir, $toolchainImage, $installCmd, $buildCmd, $recipeEnv, $cached, $frontend['root']);
            } elseif (! HostNodeBuild::isBunImage($image)) {
                throw $e;
            } else {
                $this->retryOnNode($logger, $e, $projectDir, $nodeImage, $install, $build, $recipeEnv, $cached, $frontend['root']);
            }
        }
    }

    /** Every workspace's `build` but a documentation site's, {@see WorkspaceBuild}. */
    private function workspaceBuild(?DeployLogger $logger, string $buildDir, string $pm): string
    {
        $build = WorkspaceBuild::of(ProjectContext::at($buildDir), $pm, 'build');
        $skipped = $build->describe();
        if ($skipped !== null) {
            $logger?->info($skipped);
        }

        return $build->command;
    }

    /**
     * The compiler image, or the PHP runtime with Node copied in when a script calls composer or php
     * (selfoss's postinstall), which exits 127 in Node.
     *
     * @param  array<string, mixed>  $package
     */
    private function frontendImage(
        string $install,
        string $nodeImage,
        string $pm,
        ?string $phpImage,
        array $package,
        string $build,
        string $buildDir
    ): string {
        $image = HostNodeBuild::compilerImage($install, $nodeImage, $pm);
        if ($image !== $nodeImage || $phpImage === null || $phpImage === '') {
            return $image;
        }
        $callsPhp = JsPackageManager::scriptsCallPhp(
            $package,
            $build,
            fn (string $file): ?string => $this->project->projectTree()->readIn($buildDir, $file)
        );

        return $callsPhp
            ? ($this->project->innerDocker()->bases()->ensureNodeBuild($phpImage, $nodeImage) ?? $image)
            : $image;
    }

    private function projectPackageManager(string $projectDir): string
    {
        $package = [];
        $raw = $this->project->projectTree()->readIn($projectDir, 'package.json');
        if ($raw !== null) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $package = $decoded;
            }
        }

        return JsPackageManager::detectPackageManager(
            ProjectContext::listRootFiles($projectDir),
            $package
        );
    }

    /**
     * Say what the build wrote before the deploy fails on the missing index.html. The failure line stays one
     * sentence, since the telemetry fingerprint groups installs by it, so the finding goes to the deploy log instead.
     */
    private function reportMissingStaticIndex(BuildOutput $build, string $failure): void
    {
        $logger = $this->project->shell()->logger();
        if ($logger === null || preg_match(self::MISSING_INDEX, $failure, $m) !== 1) {
            return;
        }
        $filesystem = $this->project->system()->filesystem();
        $appDir = $build->appDir();
        $dir = $m[1] === '.' ? $appDir : $appDir.'/'.$m[1];
        try {
            $exists = $filesystem->directoryExists($dir);
            $logger->warn(StaticOutputReport::describe(
                $m[1],
                $exists ? $filesystem->ls($dir) : [],
                $exists,
                static fn (string $relative): bool => $filesystem->fileExists($appDir.'/'.$relative),
                $this->staticPagesNote($build, $m[1])
            ));
        } catch (\Throwable) {
        }
    }

    /**
     * Where an Astro project's pages are when the build wrote none: its sources are not index.html files, so the
     * report would otherwise say the project has no page at all ({@see AstroPages::noPagesNote()}).
     */
    private function staticPagesNote(BuildOutput $build, string $output): ?string
    {
        if ($output === '.' || ($build->decision['strategy'] ?? null) !== Strategies::ASTRO) {
            return null;
        }

        try {
            return AstroPages::noPagesNote($build->appDir());
        } catch (\Throwable) {
            return null;
        }
    }

    /** A host-run Node app runs from the node_modules its install left in the checkout. */
    private function assertNodeModules(string $appDir): void
    {
        if (! $this->project->system()->filesystem()->directoryExists($appDir.'/node_modules')) {
            throw new \Exception('Install finished but node_modules is missing');
        }
    }

    /**
     * Build the frontends a Go program embeds ({@see GoEmbeddedFrontends}); not fatal, since one it embeds
     * fails the Go build on the same embed error, with this output above it.
     */
    private function buildGoEmbeddedFrontends(string $projectDir, bool $cached): void
    {
        $logger = $this->project->shell()->logger();
        foreach (GoEmbeddedFrontends::plan($projectDir, static fn (string $line) => $logger?->info($line)) as $frontend) {
            $dir = $frontend['dir'];
            $logger?->info('Building the frontend in '.($dir === '' ? 'the project root' : $dir.'/')
                ." first: {$frontend['embed']} is embedded by the Go build and is not in the checkout");
            try {
                $this->runContainer($projectDir, $frontend['image'], $frontend['install'], $frontend['build'], [], $cached, true, $dir);
            } catch (DeployCancelledException $e) {
                throw $e;
            } catch (\Exception $e) {
                $logger?->info("The frontend build in {$dir}/ failed; compiling Go without it: ".$e->getMessage());
            }
        }
    }

    /**
     * The `.output` folders below $appDir holding a Nitro server, as a workspace's build writes beside its Vite root
     * (wemux: apps/web/.output); none when they cannot be listed.
     *
     * @return list<string>
     */
    private function nitroOutputs(string $appDir): array
    {
        $root = rtrim($appDir, '/');
        try {
            $listing = $this->project->system()->exec(StandaloneNodeServe::nestedEntriesArgv($root), [], 60);
        } catch (\Exception) {
            return [];
        }

        return StandaloneNodeServe::nestedOutputDirs($root, $listing);
    }

    /**
     * A command runtime's compile image: Rust's, Ruby's and Java's own, else PythonBase's answer, the one
     * FrameworkStrategy writes, so a venv built here imports there; others pass through unchanged.
     *
     * @param  array<string, mixed>  $decision
     */
    private function commandRuntimeImage(array $decision, string $projectDir): string
    {
        $declared = trim((string) ($decision['image'] ?? ''));
        $strategy = $decision['strategy'] ?? null;

        if ($strategy === Strategies::RUST) {
            return $this->rustCompileImage($declared, $projectDir);
        }
        if ($strategy === Strategies::RUBY) {
            return $this->rubyCompileImage($declared, $projectDir);
        }
        if ($strategy === Strategies::JAVA && $declared !== '') {
            return $this->javaCompileImage($declared, $projectDir);
        }
        if ($strategy === Strategies::PYTHON || $strategy === Strategies::DJANGO) {
            return $this->pythonCompileImage($declared, $projectDir);
        }

        return PythonBase::imageFor($this->project, $projectDir, $declared);
    }

    /**
     * Python builds in the shared base carrying the headers a source build needs ({@see PythonBase}), plus
     * Node when the project's own setup script builds a frontend (omnigent's web UI). Only the build gets
     * Node: the wheel carries what it produced, and the container still runs the recipe's image.
     */
    private function pythonCompileImage(string $declared, string $projectDir): string
    {
        $image = PythonBase::imageFor($this->project, $projectDir, $declared);
        $node = BuildTooling::nodeImageFor($projectDir);

        return $node === null
            ? $image
            : ($this->project->innerDocker()->bases()->ensureNodeBuild($image, $node) ?? $image);
    }

    /**
     * Rust compiles in the full image (slim has no g++, make, pkg-config or OpenSSL headers), plus the tools
     * its build scripts call and the rustup components its cargo config requires;
     * {@see bundleRustRuntimeLibraries()} covers the gap. A project's own build script that runs npm or pnpm
     * needs a Node toolchain beside cargo, which no apt package here provides.
     */
    private function rustCompileImage(string $declared, string $projectDir): string
    {
        $image = RustRuntime::compileImage($declared);
        $packages = RustBuildTools::packages($projectDir);
        $components = RustBuildTools::components($projectDir);
        if ($packages !== [] || $components !== []) {
            $image = $this->project->innerDocker()->bases()->ensureRustBuild($image, $packages, $components) ?? $image;
        }
        $node = RustBuildTools::nodeImageFor($projectDir);
        if ($node !== null) {
            return $this->project->innerDocker()->bases()->ensureNodeBuild($image, $node) ?? $image;
        }

        return $image;
    }

    /**
     * Ruby gems are often native, so they compile in the PanelAlpha base with the apt packages, the image
     * the container runs.
     */
    private function rubyCompileImage(string $declared, string $projectDir): string
    {
        $app = RubyApp::at($projectDir, ProjectContext::listRootFiles($projectDir));
        $base = $this->project->innerDocker()->ensureRubyBaseImage(
            RubyRuntime::imageFor($app->project),
            SystemPackages::for($app->gemfile())
        );

        return $base ?: $declared;
    }

    /**
     * A Java build that runs npm (Tolgee's Gradle scripts) compiles with Node copied in; the container still
     * runs $declared.
     */
    private function javaCompileImage(string $declared, string $projectDir): string
    {
        $node = JavaNodeTooling::nodeImageFor($projectDir);
        if ($node !== null) {
            return $this->project->innerDocker()->bases()->ensureNodeBuild($declared, $node) ?? $declared;
        }

        return $declared;
    }

    /**
     * The engine's JDK image for the JDK the build asked for ({@see JdkRefusal}): a release javac refused (a
     * fetched parent pom can set one detection never saw), an enforcer's range, or the older release the pom
     * declares when its compiler plugin cannot run on this one. Null when it ran on that image or the recipe
     * names its own.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function retryJdkImage(array $decision, string $failure): ?string
    {
        if (($decision['strategy'] ?? null) !== Strategies::JAVA) {
            return null;
        }
        $declared = trim((string) ($decision['image'] ?? ''));
        foreach (is_array($decision['requirements'] ?? null) ? $decision['requirements'] : [] as $requirement) {
            if (! $requirement instanceof Requirement || $requirement->id !== 'java'
                || preg_match('/^(\d+)-(maven|gradle)$/', $requirement->version, $tool) !== 1
                || JavaRuntime::imageTag($requirement->version) !== $declared
            ) {
                continue;
            }
            $image = self::wantedJdkImage($failure, $tool[2], (int) $tool[1], $requirement->constraint);

            return $image !== $declared ? $image : null;
        }

        return null;
    }

    private static function wantedJdkImage(string $failure, string $tool, int $current, string $constraint): ?string
    {
        $wanted = JdkRefusal::wanted($failure, $current, ctype_digit($constraint) ? (int) $constraint : null);
        if ($wanted === null) {
            return null;
        }
        $toolchain = $wanted['max'] === PHP_INT_MAX && ! $wanted['newest']
            ? JavaRuntime::toolchain($tool, $wanted['min'])
            : JavaRuntime::toolchainIn($tool, $wanted['min'], $wanted['max'], $wanted['newest']);

        return $toolchain === null ? null : JavaRuntime::imageTag($toolchain);
    }

    /**
     * Compile again on $jdkImage, then run the app on it: a class file built for a newer release does not
     * load on the older JDK.
     *
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $env
     */
    private function compileOnOtherJdk(
        array $decision,
        string $projectDir,
        string $jdkImage,
        string $install,
        string $build,
        array $env,
        string $appRoot
    ): void {
        $declared = trim((string) ($decision['image'] ?? ''));
        $this->project->shell()->logger()?->info(
            "The build refused the JDK in {$declared}; compiling again with {$jdkImage}, the JDK it asked for"
        );
        $image = $this->commandRuntimeImage(['image' => $jdkImage] + $decision, $projectDir);
        $this->runContainer($projectDir, $image, $install, $build, $env, false, false, $appRoot);
        $this->project->composeWriter()->replaceAppImage(
            $declared,
            $jdkImage,
            $this->project->userModel()->getChownString()
        );
    }

    /**
     * The Debian Go image for a Go compile in the alpine one that failed on packages it needs cgo for
     * ({@see GoRuntime::cgoDiagnosis()}); null for any other failure, strategy or image, an operator's own included.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function retryCgoImage(array $decision, string $image, string $failure): ?string
    {
        if (($decision['strategy'] ?? null) !== Strategies::GO
            || trim((string) ($decision['image'] ?? '')) !== $image
            || GoRuntime::cgoPackages($failure) === []
        ) {
            return null;
        }

        return GoRuntime::cgoImage($image);
    }

    /**
     * Compile again where cgo works, then run the app there: the binary links glibc, which alpine lacks.
     *
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $env
     */
    private function compileWithCgo(
        array $decision,
        \Exception $failure,
        string $projectDir,
        string $image,
        string $cgoImage,
        string $install,
        string $build,
        array $env,
        string $appRoot
    ): void {
        $logger = $this->project->shell()->logger();
        $logger?->info(
            'The Go build needs cgo for '.implode(', ', GoRuntime::cgoPackages($failure->getMessage()))
            ." and {$image} has no C compiler; compiling again in {$cgoImage}, which the app then runs on"
        );
        $this->runContainer($projectDir, $cgoImage, $install, $build, $env, false, false, $appRoot);
        if (! $this->project->composeWriter()->replaceAppImage($image, $cgoImage, $this->project->userModel()->getChownString())) {
            $logger?->warn("Could not point the app at {$cgoImage}; it may not start on {$image}");
        }
    }

    /**
     * A Rust binary can link a library only the build image has (focus_flow_cloud's libpq): checked in the
     * runtime image, and only a gap costs the other two containers. {@see RustRuntimeLibraries}
     */
    private function bundleRustRuntimeLibraries(string $projectDir, string $compileImage, string $runtimeImage): void
    {
        if ($runtimeImage === '' || $runtimeImage === $compileImage) {
            return;
        }
        if (! $this->runtimeLacksRustLibraries($projectDir, $runtimeImage)) {
            return;
        }

        $this->project->shell()->logger()?->info(
            "Bundling the libraries {$runtimeImage} lacks from {$compileImage} into ".RustRuntimeLibraries::DIR
        );
        $this->runRustLibraries($projectDir, $compileImage, RustRuntimeLibraries::BUNDLE);
        $this->runRustLibraries($projectDir, $runtimeImage, RustRuntimeLibraries::VERIFY);
    }

    /** False too when the runtime image cannot even run the check: it then starts unbundled. */
    private function runtimeLacksRustLibraries(string $projectDir, string $runtimeImage): bool
    {
        try {
            $this->runRustLibraries($projectDir, $runtimeImage, RustRuntimeLibraries::CHECK);
        } catch (DeployCancelledException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->project->shell()->logger()?->info(
                "Could not check the Rust binary against {$runtimeImage}: ".$e->getMessage()
            );

            return false;
        }

        return $this->project->system()->filesystem()->fileExists($projectDir.'/'.RustRuntimeLibraries::MISSING_FILE);
    }

    /**
     * The PHP minor the app runs on, from the app_root's composer.json (phpBB's `phpBB/`), so the host install
     * resolves for it rather than for the Composer image's own PHP.
     */
    private function targetPhpMinor(string $appRoot = ''): ?string
    {
        $composerJson = $this->projectComposerJson($appRoot);
        if ($composerJson === null) {
            return null;
        }

        return PhpRuntime::requirementFor($composerJson, $this->projectComposerLock($appRoot))->version;
    }

    /** The project's composer.lock from the app_root, or null when it ships none. */
    private function projectComposerLock(string $appRoot = ''): ?string
    {
        return $this->readFromAppRoot($appRoot, 'composer.lock');
    }

    /** The project's composer.json, from the same subtree as its lock. */
    private function projectComposerJson(string $appRoot = ''): ?string
    {
        return $this->readFromAppRoot($appRoot, 'composer.json');
    }

    /** Read through readIn(): read() wants an absolute path and silently answers null for a relative one. */
    private function readFromAppRoot(string $appRoot, string $file): ?string
    {
        $projectDir = $this->project->engineAccount()->projectDir();

        return $this->project->projectTree()->readIn($projectDir, self::subtreePrefix($appRoot).$file);
    }

    private static function subtreePrefix(string $appRoot): string
    {
        $root = trim($appRoot, '/');

        return $root === '' ? '' : $root.'/';
    }

    /** {@see PhpHostBuild::mirrorsRuntimeLock()}, for the manifest's subtree. */
    private function mirrorsRuntimeLock(string $appRoot = ''): bool
    {
        $composerJson = $this->projectComposerJson($appRoot);

        return $composerJson !== null
            && PhpHostBuild::mirrorsRuntimeLock($composerJson, $this->projectComposerLock($appRoot));
    }

    /**
     * Whether the lock pins a PHP its own packages reject, or holds a package rejecting the PHP composer.json
     * allows and the deploy runs; never without a composer.json, which a bare lock cannot install without.
     */
    private function lockPhpContradicted(string $appRoot = ''): bool
    {
        if ($this->projectComposerJson($appRoot) === null) {
            return false;
        }

        $lock = $this->projectComposerLock($appRoot);
        if (PhpRuntime::lockedPhpContradicted($lock)) {
            return true;
        }
        $minor = $this->targetPhpMinor($appRoot);
        $package = $minor === null ? null
            : PhpRuntime::lockedPackageRejecting($this->projectComposerJson($appRoot), $lock, $minor);
        if ($package !== null) {
            $this->project->shell()->logger()?->info(
                "composer.lock holds {$package}, which rejects PHP {$minor} that composer.json allows; "
                .'installing the locked set without the php platform check'
            );
        }

        return $package !== null;
    }

    /**
     * The PHP project's own build on the host, in the image it is served from, vendor/ landing in the mount;
     * throws, so dependencies that do not resolve fail the deploy rather than 500 on the first request.
     *
     * @param  array<string, mixed>  $decision  the matched manifest's: `install_command` and `build_command`
     * @param  list<string>  $extensions  the extras the base image was named with
     * @param  list<string>  $packages  the system packages it was named with
     */
    public function runPhpBuild(
        string $image,
        array $decision,
        string $appRoot = '',
        bool $hasComposer = false,
        array $extensions = [],
        array $packages = []
    ): void {
        $install = is_string($decision['install_command'] ?? null) ? $decision['install_command'] : '';
        $build = is_string($decision['build_command'] ?? null) ? $decision['build_command'] : '';
        if (PhpHostBuild::script($install, $build, $hasComposer) === '') {
            return;
        }

        $account = $this->project->engineAccount();
        $manifest = $this->runtimeComposerManifest($account->projectDir(), $appRoot);
        $script = $this->phpBuildScript($install, $build, $hasComposer, $appRoot, $manifest);

        $logger = $this->project->shell()->logger();
        $withCache = $this->prepareCache();
        $logger?->info('Resolving PHP dependencies on host');

        $image = $this->accountImage($image, $extensions, $packages);

        try {
            $this->runPhpHostBuild($account, $image, $script, $appRoot, $withCache, $manifest);
        } catch (\Exception $failure) {
            if ($failure instanceof DeployCancelledException || ! ComposerStaleLock::refusedBy($failure->getMessage())) {
                throw $failure;
            }
            $this->resolveWithoutStaleComposerLock($logger, $account, $image, $install, $build, $hasComposer, $appRoot, $withCache);
        }

        $logger?->ok('PHP dependencies resolved on host');
    }

    private function runPhpHostBuild(
        EngineAccount $account,
        string $image,
        string $script,
        string $appRoot,
        bool $withCache,
        ?string $manifest
    ): void {
        $process = $this->runHostBuild(
            static fn (HostBuilder $builder): array => $builder->phpBuildArgv($account, $image, $script, $appRoot, $withCache, $manifest),
            self::PHP_BUILD_TIMEOUT_SECONDS
        );

        if (! $process->isSuccessful()) {
            throw $this->hostBuildFailure($process, 'Host PHP build failed');
        }
    }

    /**
     * The build again from composer.json alone when composer install refused a composer.lock the manifest has moved
     * past: the lock is not copied beside the runtime manifest and require-dev is dropped as it is for a project that
     * commits no lock, so Composer resolves the dependencies composer.json declares. The checkout keeps its lock.
     */
    private function resolveWithoutStaleComposerLock(
        ?DeployLogger $logger,
        EngineAccount $account,
        string $image,
        string $install,
        string $build,
        bool $hasComposer,
        string $appRoot,
        bool $withCache
    ): void {
        $manifest = $this->runtimeComposerManifest($account->projectDir(), $appRoot, true);
        $script = $this->phpBuildScript($install, $build, $hasComposer, $appRoot, $manifest, true);
        $logger?->warn(
            'The committed composer.lock is out of date with composer.json, so composer install refused it; '
            .'resolving dependencies from composer.json instead'
        );
        $this->runPhpHostBuild($account, $image, $script, $appRoot, $withCache, $manifest);
    }

    /**
     * The host build's script: pinned to the engine's PHP minor, without the platform check for a lock that
     * contradicts itself (egroupware), plugins only under the engine's $manifest.
     */
    private function phpBuildScript(
        string $install,
        string $build,
        bool $hasComposer,
        string $appRoot,
        ?string $manifest,
        bool $withoutLock = false
    ): string {
        return PhpHostBuild::script(
            $install,
            $build,
            $hasComposer,
            $this->targetPhpMinor($appRoot),
            ! $withoutLock && $this->lockPhpContradicted($appRoot),
            $manifest !== null,
            $manifest !== null && ! $withoutLock && $this->mirrorsRuntimeLock($appRoot),
            $this->projectComposerJson($appRoot)
        );
    }

    /**
     * Prepare the account's project caches, and say whether a build can use them: the account's container must mount
     * them, which one made before they existed does not until it is recreated. Without them the node_modules mount
     * must go too, or the account's daemon creates it as root and the build cannot write.
     */
    private function prepareCache(): bool
    {
        return $this->cacheReady = $this->projectCacheMounted();
    }

    private function projectCacheMounted(): bool
    {
        if (! $this->project->accountMountsProjectCache()) {
            $this->project->shell()->logger()?->info(
                'This account\'s container predates the build cache, so this build runs without it; '
                    .'it is mounted once the account\'s container is recreated'
            );

            return false;
        }

        try {
            $this->project->system()->exec(
                $this->hostBuilder()->prepareCacheArgv($this->project->engineAccount()),
                [],
                30
            );

            return true;
        } catch (\Exception $e) {
            $this->project->shell()->logger()?->info(
                'Build cache unavailable, compiling without it: '.$e->getMessage()
            );

            return false;
        }
    }

    /**
     * The package.json in `$root` (relative to the checkout), decoded, when it has a non-empty build script.
     *
     * @return ?array<string, mixed>
     */
    private function packageWithBuild(string $projectDir, string $root): ?array
    {
        $package = $this->packageJson($projectDir, $root);
        if ($package === null) {
            return null;
        }
        $build = is_array($package['scripts'] ?? null) ? ($package['scripts']['build'] ?? null) : null;

        return is_string($build) && $build !== '' ? $package : null;
    }

    /**
     * The package.json in `$root` (relative to the checkout), decoded; null when absent or not a JSON object.
     *
     * @return ?array<string, mixed>
     */
    private function packageJson(string $projectDir, string $root): ?array
    {
        $raw = $this->project->projectTree()->readIn($projectDir, self::subtreePrefix($root).'package.json');
        $package = $raw === null ? null : json_decode($raw, true);

        return is_array($package) ? $package : null;
    }

    /** Composer's `config.vendor-dir`, or `vendor` for anything that could leave the project. */
    private static function vendorDir(string $composerJson): string
    {
        $decoded = json_decode($composerJson, true);
        $dir = is_array($decoded) && is_array($decoded['config'] ?? null) ? ($decoded['config']['vendor-dir'] ?? null) : null;
        $dir = is_string($dir) ? rtrim($dir, '/') : '';

        return AppRoot::relative(['app_root' => $dir]) ?: 'vendor';
    }

    /** Composer install on the host, from the same runtime manifest runPhpBuild() resolves. */
    private function runComposer(string $appRoot = ''): void
    {
        $account = $this->project->engineAccount();
        $phpMinor = $this->targetPhpMinor($appRoot);
        $manifest = $this->runtimeComposerManifest($account->projectDir(), $appRoot);

        $process = $this->runHostBuild(
            static fn (HostBuilder $builder): array => $builder->composerInstallArgv($account, $phpMinor, $manifest, $appRoot),
            self::COMPOSER_INSTALL_TIMEOUT_SECONDS
        );

        if (! $process->isSuccessful()) {
            throw $this->hostBuildFailure($process, 'Host Composer install failed');
        }
    }

    /**
     * The engine's runtime manifest written beside the app_root's composer.json, by its relative name; null
     * without a composer.json or a write, and Composer then reads composer.json with `--no-plugins`.
     */
    private function runtimeComposerManifest(string $projectDir, string $appRoot = '', bool $withoutLock = false): ?string
    {
        $appDir = rtrim($projectDir.'/'.trim($appRoot, '/'), '/');
        $files = $this->project->projectTree();

        $composerJson = $files->readIn($appDir, 'composer.json');
        if ($composerJson === null) {
            return null;
        }

        $composerLock = $withoutLock ? null : $files->readIn($appDir, 'composer.lock');
        $runtime = PhpHostBuild::runtimeManifest($composerJson, $composerLock);
        if ($runtime === null || ! $this->writeRuntimeManifest($appDir, $runtime, $composerLock, $withoutLock)) {
            return null;
        }

        return PhpHostBuild::RUNTIME_MANIFEST_FILE;
    }

    /**
     * The lock is copied beside the manifest every time: Composer looks for the lock named after the manifest,
     * and would otherwise resolve the whole graph remotely.
     */
    private function writeRuntimeManifest(string $appDir, string $runtime, ?string $composerLock, bool $withoutLock = false): bool
    {
        $filesystem = $this->project->system()->filesystem();
        $chown = $this->project->userModel()->getChownString();
        try {
            $filesystem->writeFileReplacingPath(
                $appDir.'/'.PhpHostBuild::RUNTIME_MANIFEST_FILE,
                $runtime,
                $chown,
                '644'
            );
            if ($composerLock !== null && trim($composerLock) !== '') {
                $filesystem->writeFileReplacingPath(
                    $appDir.'/'.PhpHostBuild::RUNTIME_LOCK_FILE,
                    $composerLock,
                    $chown,
                    '644'
                );
            } elseif ($withoutLock && $filesystem->fileExists($appDir.'/'.PhpHostBuild::RUNTIME_LOCK_FILE)) {
                $this->project->system()->exec(
                    Privileged::files()->removeIfExists($appDir.'/'.PhpHostBuild::RUNTIME_LOCK_FILE)
                );
            }
        } catch (\Exception $e) {
            $this->project->shell()->logger()?->warn(
                'Could not write a runtime-only Composer manifest, resolving from composer.json: '
                    .$e->getMessage()
            );

            return false;
        }

        return true;
    }

    /** @param  array<string, mixed>  $env */
    private function runContainer(
        string $projectDir,
        string $image,
        string $install,
        string $build,
        array $env = [],
        bool $isolateNodeModules = true,
        bool $isNode = true,
        string $appRoot = ''
    ): void {
        $account = $this->compilingAccount($projectDir);
        if ($isNode) {
            $env = $this->withNodeModulesLinker($env, $projectDir, $appRoot);
            $env = $this->withoutUnusableYarnPath($env, $projectDir, $appRoot);
            $build = $this->withLegacyOpenssl($build, $projectDir, $appRoot);
        }
        $image = $this->accountImage($image);
        $this->runCompile(
            static fn (HostBuilder $builder): array => $builder->nodeBuildArgv(
                $account,
                $image,
                $install,
                $build,
                $env,
                $isolateNodeModules,
                $isNode,
                $appRoot
            )
        );
    }

    /** One of the {@see RustRuntimeLibraries} steps, in $image. */
    private function runRustLibraries(string $projectDir, string $image, string $step): void
    {
        $account = $this->compilingAccount($projectDir);
        $image = $this->accountImage($image);
        $this->runCompile(static fn (HostBuilder $builder): array => $builder->rustLibrariesArgv($account, $image, $step));
    }

    private function compilingAccount(string $projectDir): EngineAccount
    {
        $account = $this->project->engineAccount();
        if ($projectDir !== $account->projectDir()) {
            throw new \InvalidArgumentException('Refusing host build outside the account project directory');
        }

        return $account;
    }

    /** @param  \Closure(HostBuilder): list<string>  $argv */
    private function runCompile(\Closure $argv): void
    {
        $process = $this->runHostBuild($argv, self::NODE_BUILD_TIMEOUT_SECONDS);
        if (! $process->isSuccessful()) {
            throw $this->afterInstall($process, $this->hostBuildFailure($process, 'Host static asset compile failed'));
        }
    }

    /** $failure as the build's when the output says the install had finished before it. */
    private function afterInstall(Process $process, \Exception $failure): \Exception
    {
        $output = $process->getOutput()."\n".$process->getErrorOutput();

        return str_contains($output, HostNodeBuild::INSTALLED_MARKER)
            ? new BuildFailedAfterInstallException($failure->getMessage())
            : $failure;
    }

    /**
     * Yarn PnP's link step deletes any node_modules, aborting with EBUSY on the isolated bind mount, and a
     * host-run app starts from a node_modules PnP never writes.
     *
     * @param  array<string, mixed>  $env
     * @return array<string, mixed>
     */
    private function withNodeModulesLinker(array $env, string $projectDir, string $appRoot): array
    {
        if (! array_key_exists('YARN_NODE_LINKER', $env) && $this->isYarnPnp($projectDir, $appRoot)) {
            $env['YARN_NODE_LINKER'] = 'node-modules';
        }

        return $env;
    }

    /**
     * {@see YarnPath}: the image's Yarn when the nearest Yarn config names a release outside the checkout or missing from it.
     *
     * @param  array<string, mixed>  $env
     * @return array<string, mixed>
     */
    private function withoutUnusableYarnPath(array $env, string $projectDir, string $appRoot): array
    {
        $ignored = ($env[YarnPath::IGNORE_ENV] ?? '1') === '1' ? $this->unusableYarnPath($projectDir, $appRoot) : null;
        if ($ignored === null) {
            return $env;
        }
        if ($this->reportedYarnPath !== $ignored) {
            $this->project->shell()->logger()?->info($ignored);
            $this->reportedYarnPath = $ignored;
        }
        $env[YarnPath::IGNORE_ENV] = '1';

        return $env;
    }

    /** Why the release path the nearest Yarn config declares cannot run, null when none is declared or it can. */
    private function unusableYarnPath(string $projectDir, string $appRoot): ?string
    {
        $tree = $this->project->projectTree();
        $filesystem = $this->project->system()->filesystem();

        return YarnPath::unusable(
            static fn (string $path): ?string => $tree->readIn($projectDir, $path),
            static fn (string $path): bool => $filesystem->fileExists(rtrim($projectDir, '/').'/'.$path),
            $appRoot
        );
    }

    /** Webpack 4 hashes with MD4, which Node 17+ refuses without the legacy OpenSSL provider. */
    private function withLegacyOpenssl(string $build, string $projectDir, string $appRoot): string
    {
        $buildDir = rtrim($projectDir, '/').(trim($appRoot, '/') === '' ? '' : '/'.trim($appRoot, '/'));
        $legacy = NodeRuntime::withLegacyOpenssl($build, $buildDir);
        if ($legacy !== $build) {
            $this->project->shell()->logger()?->info('Webpack 4 build: enabling the OpenSSL legacy provider');
        }

        return $legacy;
    }

    private function isYarnPnp(string $projectDir, string $appRoot): bool
    {
        $prefix = self::subtreePrefix($appRoot);
        $tree = $this->project->projectTree();
        $package = json_decode((string) $tree->readIn($projectDir, $prefix.'package.json'), true);

        return JsPackageManager::isYarnPnp(
            is_array($package) ? $package : [],
            $tree->readIn($projectDir, $prefix.'.yarnrc.yml'),
            $tree->readIn($projectDir, $prefix.'yarn.lock')
        );
    }

    /**
     * Why a host build container failed; an OOM kill is named outright, since it may leave no text of its own.
     */
    private function hostBuildFailure(Process $process, string $fallback): HostBuildFailedException
    {
        $message = FailureOutput::fromStreams($process->getErrorOutput(), $process->getOutput());
        if (str_contains($process->getErrorOutput(), DindHostBuilder::SERVER_OOM_REPORT)) {
            $message = 'The server ran out of memory during the host build, and the kernel killed the build while its '
                .'container was below its limit of '.$this->hostBuilder()->memoryLimitMb().' MB. The memory went to '
                .'the server\'s other projects and builds; neither DEPLOY_BUILD_MEMORY nor the project\'s memory limit '
                .'would have helped.'
                .($message === '' ? '' : "\n".$message);
        } elseif ($process->getExitCode() === 137 || str_contains($process->getErrorOutput(), DindHostBuilder::OOM_REPORT)) {
            $message = 'The host build container ran out of memory at its limit of '
                .$this->hostBuilder()->memoryLimitMb().' MB and the kernel killed the build. That limit is set '
                .'for the server (DEPLOY_BUILD_MEMORY), not by the project\'s memory limit.'
                .($message === '' ? '' : "\n".$message);
        }

        return new HostBuildFailedException($message !== '' ? $message : $fallback);
    }

    /**
     * The image a build runs, put into the account's daemon: ours built on the host and carried over through the
     * cache registry, a public one pulled (and re-pulled once per deploy); failing the deploy when ours cannot be.
     *
     * @param  list<string>  $extensions  the extras a PHP base was named with
     * @param  list<string>  $packages  the system packages it was named with
     */
    private function accountImage(string $image, array $extensions = [], array $packages = []): string
    {
        if (isset($this->inAccount[$image])) {
            return $image;
        }
        $this->project->shell()->logger()?->dim("Build image: {$image}");
        $inner = $this->project->innerDocker();
        if (! self::isBuiltHere($image)) {
            $inner->ensureCurrentImage($image);
        } elseif (! $inner->bases()->ensureOnHost($image, $extensions, $packages) || ! $inner->seeding()->provideFromStores($image)) {
            throw new \RuntimeException(self::sharedBaseNotProvided($image));
        }
        $this->inAccount[$image] = true;

        return $image;
    }

    /** One of our images: a shared base, or a build image made from a stock one on this host. */
    private static function isBuiltHere(string $image): bool
    {
        return BuiltImage::isOurs($image) || str_starts_with($image, 'panelalpha/');
    }

    /** The stock image a shared base was made from lacks what is baked into it, so the build cannot run on that. */
    private static function sharedBaseNotProvided(string $image): string
    {
        $stock = BuiltImage::sourceImage($image);

        return "The image {$image} could not be built on this server or carried into the account; see the lines above. "
            .'The build runs on that image, and the stock '.($stock ?? 'image it was made from')
            .' lacks what is baked into it (Composer, for a PHP base). Deploy again once the cause above is fixed; '
            .'`php artisan system:image:prewarm` builds a shared base ahead of a deploy.';
    }

    /**
     * Run one build container holding the engine's build slot: each may take half the server's RAM,
     * so two at once can exhaust it; {@see HostBuildSlot}.
     *
     * @param  callable(HostBuilder): list<string>  $argvFor
     */
    private function runHostBuild(callable $argvFor, int $timeout): Process
    {
        $shell = $this->project->shell();
        $logger = $shell->logger();

        return HostBuildSlot::run(
            function () use ($logger, $shell, $argvFor, $timeout): Process {
                $builder = $this->hostBuilder();
                $this->announceBuildMemory($logger, $builder);
                $argv = $argvFor($builder);

                if ($logger === null) {
                    return $this->project->system()->runProcess($argv, [], $timeout);
                }
                $logger->throwIfCancelled();
                $process = $shell->streamProcess($argv, [], $timeout, $logger);
                $logger->throwIfCancelled();

                return $process;
            },
            static fn () => $logger?->info('Waiting for the host build slot: another deploy is building on this server')
        );
    }

    /** Say what the build container gets and who sets it, once per deploy and again only if the figure changes. */
    private function announceBuildMemory(?DeployLogger $logger, HostBuilder $builder): void
    {
        if ($logger === null) {
            return;
        }
        $key = $logger->getDeployId().'|'.$builder->memoryLimitMb();
        if ($key === $this->memoryAnnouncedIn) {
            return;
        }
        $this->memoryAnnouncedIn = $key;
        $logger->info(self::buildMemoryLine($builder->memoryLimitMb(), $builder->memoryOrigin()));
    }

    public static function buildMemoryLine(int $memoryMb, ?BuildMemory $origin = null): string
    {
        $line = 'Build container memory: '.$memoryMb.' MB, ';

        $host = $origin?->host !== null && $origin->host->totalMb > 0 ? $origin->host : null;
        $ceiling = $host === null ? '' : 'at most half the server\'s '.$host->totalMb.' MB and never more than its RAM less '
            .$host->engineMb.' MB for the engine (DEPLOY_ENGINE_MEMORY)';
        if ($origin?->source === BuildMemory::HOST) {
            return $line.($host === null
                ? 'the default, since the server\'s RAM could not be read; DEPLOY_BUILD_MEMORY replaces it'
                : DindEngine::MAX_BUILD_MEMORY_MB.' MB by default, '.$ceiling
                    .'; DEPLOY_BUILD_MEMORY replaces the default, up to '.DindEngine::buildCeilingMb($host).' MB');
        }
        if ($origin?->source === BuildMemory::SETTING_CAPPED) {
            return $line.'DEPLOY_BUILD_MEMORY held to '.$ceiling;
        }
        if ($origin?->source === BuildMemory::ACCOUNT) {
            return $line.'held to the project\'s memory limit, which the build shares with the project\'s running apps';
        }

        return $line.'set for the server by DEPLOY_BUILD_MEMORY, within the project\'s memory limit';
    }
}
