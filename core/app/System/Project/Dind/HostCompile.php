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
use App\Lib\Deploy\Dind\BuildNetwork;
use App\Lib\Deploy\Dind\DindEngine;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Dind\HostBuildSlot;
use App\Lib\Deploy\Engine\BuildMemory;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Engine\HostBuilder;
use App\Lib\Deploy\EnvFile;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Platform\Runtime\GoEmbeddedFrontends;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\Lib\Deploy\Platform\Runtime\HostBuildCommands;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\JavaNodeTooling;
use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use App\Lib\Deploy\Platform\Runtime\JdkRefusal;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\MissingBuildTool;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Runtime\PhpRuntime;
use App\Lib\Deploy\Platform\Runtime\Python\BuildTooling;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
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
use App\System\Privileged\BuildStep;
use App\System\Privileged\PhpBuildSteps;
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

    /**
     * Set when the build network could not be made; see prepareBuildNetwork(). A flag, not a builder: the
     * builder differs by the project's memory limit.
     */
    private bool $buildNetworkUnavailable = false;

    /** @var array<string, true> public images already re-pulled on the host this deploy */
    private array $refreshedOnHost = [];

    /** @var array<string, true> our images put on the host this deploy */
    private array $providedOnHost = [];

    /** The Yarn release path already reported as not followed this deploy. */
    private ?string $reportedYarnPath = null;

    public function __construct(DindProject $project)
    {
        $this->project = $project;
    }

    private function hostBuilder(): HostBuilder
    {
        $builder = $this->project->engine()->hostBuilder();

        return $this->buildNetworkUnavailable && $builder instanceof DindHostBuilder
            ? $builder->withoutNetwork()
            : $builder;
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
        $image = $this->hostImage($image);
        $commands = HostBuildCommands::of($install, $build);
        $process = $this->runHostBuild(
            static fn (HostBuilder $builder): array => $builder->siteBuildArgv($account, $image, $commands, $env, $appRoot),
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
            $this->runContainer($projectDir, $image, $installCmd, $buildCmd, $recipeEnv, $isolateNodeModules, $isNode, $appRoot, $this->engineSteps($decision, $projectDir));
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
     * The steps the engine resolved for this project that the root broker writes itself, by the text the decision holds
     * for each, resolved in the application's directory: the Go build, the Rust packages and locked build, the Gradle
     * wrapper and the Java artifact check, the Python virtualenv.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, BuildStep>
     */
    private function engineSteps(array $decision, string $projectDir): array
    {
        $appDir = AppRoot::path($projectDir, $decision);

        return match ($decision['strategy'] ?? null) {
            Strategies::GO => GoRuntime::buildSteps($appDir, $this->project->userModel()->getGitRepo()),
            Strategies::RUST => RustRuntime::buildSteps($appDir),
            Strategies::JAVA => JavaRuntime::buildSteps($appDir),
            Strategies::PYTHON, Strategies::DJANGO => self::pythonSteps(ProjectContext::at($appDir)),
            default => [],
        };
    }

    /** @return array<string, BuildStep> */
    private static function pythonSteps(ProjectContext $context): array
    {
        return PythonRuntime::installSteps($context->files, $context->contents('pyproject.toml'));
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
        $this->runContainer($projectDir, $image, $unfrozen, $build, $env, $isolateNodeModules, true, $appRoot, StaleLockfile::keptSteps($install));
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
     * retry can only fail that way, so the bun failure is the one reported, then and whenever the retry
     * dies on a missing bun.
     *
     * A retry that never got the install through does not become the deploy's cause: it is a stand-in that resolved
     * the tree afresh, without the project's bun lockfile, so its own error is a statement about npm's resolution and
     * not about the project — a peer refusal there reported a project's missing tool (a `prepare` script calling go or
     * npm) as "the project's dependencies conflict with each other". The bun attempt's failure is what the deploy
     * stopped on, so it is carried on and reported; the retry's own failure goes to the log for whoever reads it.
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
        foreach (array_unique($dirs) as $dir) {
            $path = rtrim($projectDir, '/').'/'.$dir;
            if ($system->filesystem()->directoryExists($path)) {
                $system->exec(Privileged::files()->changeOwnerRecursively($chown, $path), [], 60);
            }
        }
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
        $dir = rtrim($projectDir, '/').'/'.$appRoot;
        clearstatcache(true);
        $real = realpath($dir);
        $base = realpath($projectDir);
        if ($real === false || $base === false || ! is_dir($real) || ! str_starts_with($real, rtrim($base, '/').'/')) {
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
        $appDir = $appRoot === '' ? $projectDir : rtrim($projectDir, '/').'/'.$appRoot;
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
     * Whether running `build` across the members can do anything at all.
     *
     * `npm run build --workspaces` is a hard failure — `npm error No workspaces found!` — when every declared
     * glob matches nothing, and `--if-present` then builds nothing for a member that exists but declares no
     * `build`. afterlogic/aurora-files is both at once: its only entry is `modules/CoreWebclient`, installed by
     * Composer (so absent from the checkout the pass reads), and that module carries no `build` script — its
     * assets come from the root's `js:build`. Nothing to run, so the pass is skipped instead of failing the
     * deploy after a fifteen-minute Composer install.
     *
     * A glob cannot be resolved here, and members pnpm lists in its own file are not read here either: both are
     * assumed to build, as before.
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
                static fn (string $relative): bool => $filesystem->fileExists($appDir.'/'.$relative)
            ));
        } catch (\Throwable) {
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
     * its build scripts call; {@see bundleRustRuntimeLibraries()} covers the gap. A project's own build script
     * that runs npm or pnpm needs a Node toolchain beside cargo, which no apt package here provides.
     */
    private function rustCompileImage(string $declared, string $projectDir): string
    {
        $image = RustRuntime::compileImage($declared);
        $tools = RustBuildTools::packages($projectDir);
        if ($tools !== []) {
            $image = $this->project->innerDocker()->bases()->ensureRustBuild($image, $tools) ?? $image;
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
        $this->runContainer($projectDir, $image, $install, $build, $env, false, false, $appRoot, $this->engineSteps($decision, $projectDir));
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
        $this->runContainer($projectDir, $cgoImage, $install, $build, $env, false, false, $appRoot, $this->engineSteps($decision, $projectDir));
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
        if (! PhpHostBuild::runsAnything(PhpHostBuild::steps($install, $build, $hasComposer))) {
            return;
        }

        $account = $this->project->engineAccount();
        $manifest = $this->runtimeComposerManifest($account->projectDir(), $appRoot);
        $steps = $this->phpBuildSteps($install, $build, $hasComposer, $appRoot, $manifest);

        $logger = $this->project->shell()->logger();
        $withCache = $this->prepareCache();
        $logger?->info('Resolving PHP dependencies on host');

        $image = $this->hostImage($image, $extensions, $packages);

        $process = $this->runHostBuild(
            static fn (HostBuilder $builder): array => $builder->phpBuildArgv($account, $image, $steps, $appRoot, $withCache, $manifest),
            self::PHP_BUILD_TIMEOUT_SECONDS
        );

        if (! $process->isSuccessful()) {
            throw $this->hostBuildFailure($process, 'Host PHP build failed');
        }

        $logger?->ok('PHP dependencies resolved on host');
    }

    /**
     * The host build's steps: pinned to the engine's PHP minor, without the platform check for a lock that
     * contradicts itself (egroupware), plugins only under the engine's $manifest.
     */
    private function phpBuildSteps(
        string $install,
        string $build,
        bool $hasComposer,
        string $appRoot,
        ?string $manifest
    ): PhpBuildSteps {
        return PhpHostBuild::steps(
            $install,
            $build,
            $hasComposer,
            $this->targetPhpMinor($appRoot),
            $this->lockPhpContradicted($appRoot),
            $manifest !== null,
            $manifest !== null && $this->mirrorsRuntimeLock($appRoot),
            $this->projectComposerJson($appRoot)
        );
    }

    /**
     * Make sure the build network exists with its firewall; both fail open with a warning, to the default
     * bridge (after a firewall flush removed Docker's chains) or to an unfiltered network.
     */
    private function prepareBuildNetwork(): void
    {
        $builder = $this->hostBuilder();
        $network = $builder instanceof DindHostBuilder ? $builder->network() : null;
        if ($network === null) {
            return;
        }

        $logger = $this->project->shell()->logger();
        if ($this->ensureBuildNetwork($network, $logger)) {
            $this->applyBuildNetworkFirewall($network, $logger);
        }
    }

    /** Create the network unless it exists; false when neither this build nor a concurrent one made it. */
    private function ensureBuildNetwork(string $network, ?DeployLogger $logger): bool
    {
        if ($this->buildNetworkExists($network)) {
            return true;
        }
        try {
            $this->project->system()->exec(BuildNetwork::createArgv($network), [], 60);
        } catch (\Exception $e) {
            if ($this->buildNetworkExists($network)) {
                return true;
            }
            $this->buildNetworkUnavailable = true;
            $logger?->warn(
                "Host build network {$network} could not be created, so this build runs on Docker's "
                    .'default bridge and can reach the host and its private network: '.trim($e->getMessage())
            );

            return false;
        }

        return true;
    }

    private function applyBuildNetworkFirewall(string $network, ?DeployLogger $logger): void
    {
        try {
            $this->project->system()->exec(BuildNetwork::firewallArgv($network), [], 60);
            $logger?->info("Host build network: {$network} (internet only)");
        } catch (\Exception $e) {
            $logger?->warn(
                "Host build network {$network} has no firewall, so this build can reach private addresses: "
                    .trim($e->getMessage())
            );
        }
    }

    private function buildNetworkExists(string $network): bool
    {
        try {
            $this->project->system()->exec(BuildNetwork::inspectArgv($network), [], 30);

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Prepare the build network and the account's host-side caches, and say whether they exist: without one
     * the node_modules mount must go too, or docker creates it as root and the build cannot write.
     */
    private function prepareCache(): bool
    {
        $this->prepareBuildNetwork();

        try {
            $this->project->system()->exec(
                $this->hostBuilder()->prepareCacheArgv($this->project->engineAccount()),
                [],
                30
            );

            return true;
        } catch (\Exception $e) {
            $this->project->shell()->logger()?->info(
                'Host build cache unavailable, compiling without it: '.$e->getMessage()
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
    private function runtimeComposerManifest(string $projectDir, string $appRoot = ''): ?string
    {
        $appDir = rtrim($projectDir.'/'.trim($appRoot, '/'), '/');
        $files = $this->project->projectTree();

        $composerJson = $files->readIn($appDir, 'composer.json');
        if ($composerJson === null) {
            return null;
        }

        $composerLock = $files->readIn($appDir, 'composer.lock');
        $runtime = PhpHostBuild::runtimeManifest($composerJson, $composerLock);
        if ($runtime === null || ! $this->writeRuntimeManifest($appDir, $runtime, $composerLock)) {
            return null;
        }

        return PhpHostBuild::RUNTIME_MANIFEST_FILE;
    }

    /**
     * The lock is copied beside the manifest every time: Composer looks for the lock named after the manifest,
     * and would otherwise resolve the whole graph remotely.
     */
    private function writeRuntimeManifest(string $appDir, string $runtime, ?string $composerLock): bool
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

    /**
     * @param  array<string, mixed>  $env
     * @param  array<string, BuildStep>  $engineSteps  the steps the engine resolved for the project, by their text
     */
    private function runContainer(
        string $projectDir,
        string $image,
        string $install,
        string $build,
        array $env = [],
        bool $isolateNodeModules = true,
        bool $isNode = true,
        string $appRoot = '',
        array $engineSteps = []
    ): void {
        $account = $this->compilingAccount($projectDir);
        $commands = HostBuildCommands::of($install, $build, $engineSteps);
        if ($isNode) {
            $env = $this->withNodeModulesLinker($env, $projectDir, $appRoot);
            $env = $this->withoutUnusableYarnPath($env, $projectDir, $appRoot);
            $commands = $this->usesLegacyOpenssl($build, $projectDir, $appRoot) ? $commands->withLegacyOpenssl() : $commands;
        }
        $image = $this->hostImage($image);
        $this->runCompile(
            static fn (HostBuilder $builder): array => $builder->nodeBuildArgv(
                $account,
                $image,
                $commands,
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
        $image = $this->hostImage($image);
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
    private function usesLegacyOpenssl(string $build, string $projectDir, string $appRoot): bool
    {
        $buildDir = rtrim($projectDir, '/').(trim($appRoot, '/') === '' ? '' : '/'.trim($appRoot, '/'));
        $legacy = NodeRuntime::withLegacyOpenssl($build, $buildDir) !== $build;
        if ($legacy) {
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
     * The image a host build runs by name, named first so the host prune keeps it: a public one refreshed,
     * ours pulled or rebuilt onto the host, failing the deploy when it cannot be.
     *
     * @param  list<string>  $extensions  the extras a PHP base was named with
     * @param  list<string>  $packages  the system packages it was named with
     */
    private function hostImage(string $image, array $extensions = [], array $packages = []): string
    {
        if (! isset($this->providedOnHost[$image]) && ! isset($this->refreshedOnHost[$image])) {
            $this->project->shell()->logger()?->dim("Host build image: {$image}");
        }
        if (! BuiltImage::isOurs($image)) {
            $this->refreshHostImage($image);

            return $image;
        }
        if (! isset($this->providedOnHost[$image])
            && ! $this->project->innerDocker()->bases()->ensureOnHost($image, $extensions, $packages)) {
            throw new \RuntimeException(self::sharedBaseNotProvided($image));
        }
        $this->providedOnHost[$image] = true;

        return $image;
    }

    /** The stock image a shared base was made from lacks what is baked into it, so the build cannot run on that. */
    private static function sharedBaseNotProvided(string $image): string
    {
        $stock = BuiltImage::sourceImage($image);

        return "The shared base image {$image} could not be built or loaded on this server; see the lines above. "
            .'The host build runs on that image, and the stock '.($stock ?? 'image it was made from')
            .' lacks what is baked into it (Composer, for a PHP base). Deploy again once the cause above is fixed; '
            .'`php artisan system:image:prewarm` builds the base ahead of a deploy.';
    }

    /**
     * A public build image (`node:22-bookworm-slim`) is re-pulled once per deploy rather than built on the
     * copy the host pulled first; a failed pull builds with that copy.
     */
    private function refreshHostImage(string $image): void
    {
        if (isset($this->refreshedOnHost[$image])) {
            return;
        }
        $this->refreshedOnHost[$image] = true;
        $argv = $this->project->innerDocker()->imageStore()->hostRefreshImageArgv($image);
        if ($argv === ['true']) {
            return;
        }
        try {
            $this->project->system()->exec($argv, [], 900);
        } catch (\Throwable $e) {
            $this->project->shell()->logger()?->info(
                "Could not refresh base image {$image} on the host; building with the copy it has: ".$e->getMessage()
            );
        }
    }

    /**
     * Run one host build container holding the engine's build slot: each may take half the server's RAM,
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
        $line = 'Host build container memory: '.$memoryMb.' MB, ';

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

        return $line.'set for the server by DEPLOY_BUILD_MEMORY; the project\'s memory limit does not apply to it';
    }
}
