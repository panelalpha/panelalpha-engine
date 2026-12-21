<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\Lib\Deploy\Compose\ComposeOverride;
use App\Lib\Deploy\Compose\ComposeValues;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Compose\FrameworkService;
use App\Lib\Deploy\Compose\PublicUrlEnvironment;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Project\ApiAccess;
use App\Lib\Ssl\LocalApiCertificate;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\Dind\Strategy\AppConfigBootstrap;
use App\System\Project\Dind\Strategy\BuildContextIgnoreWriter;
use App\System\Project\Dind\Strategy\DockerfileStrategy;
use App\System\Project\Dind\Strategy\EntrypointWriter;
use App\System\Project\Dind\Strategy\FrameworkStrategy;
use App\System\Project\Dind\Strategy\ManifestDatabase;
use App\System\Project\Dind\Strategy\PhpStrategy;
use App\System\Project\Dind\Strategy\PrepareStage;
use App\System\Project\Dind\Strategy\RailpackStrategy;
use App\System\Project\Dind\Strategy\RubyStrategy;
use App\System\Project\Dind\Strategy\UserComposeStrategy;
use App\System\Services\Pgsql;

/**
 * Dispatches a detect decision to the {@see Strategy} writer that puts the compose file (and what it
 * references) into ~/project; the writers reach their shared services back through the accessors here.
 */
class DeployStrategy
{
    private DindProject $dind;

    private ?RuntimeSidecars $runtimeSidecars = null;

    private ?AppConfigBootstrap $bootstrap = null;

    private ?PrepareStage $prepare = null;

    private ?EntrypointWriter $entrypoint = null;

    private ?AccountSecrets $secrets = null;

    private ?ManifestDatabase $database = null;

    /** The app config of the deploy in flight, for {@see composeDecision()}. */
    private ?AppConfig $appConfig = null;

    private ?UserComposeStrategy $userCompose = null;

    private ?DockerfileStrategy $dockerfile = null;

    private ?RubyStrategy $ruby = null;

    private ?PhpStrategy $php = null;

    private ?FrameworkStrategy $framework = null;

    private ?RailpackStrategy $railpack = null;

    private ?BuildContextIgnoreWriter $contextIgnore = null;

    public function __construct(DindProject $dind)
    {
        $this->dind = $dind;
    }

    public function sidecars(): RuntimeSidecars
    {
        return $this->runtimeSidecars ??= new RuntimeSidecars($this->dind);
    }

    public function prepare(): PrepareStage
    {
        return $this->prepare ??= new PrepareStage($this->dind);
    }

    public function entrypoint(): EntrypointWriter
    {
        return $this->entrypoint ??= new EntrypointWriter($this->dind);
    }

    public function contextIgnore(): BuildContextIgnoreWriter
    {
        return $this->contextIgnore ??= new BuildContextIgnoreWriter($this->dind);
    }

    public function secrets(): AccountSecrets
    {
        return $this->secrets ??= new AccountSecrets($this->dind);
    }

    /** A manifest's `database:` for the writers outside the PHP strategy. */
    public function database(): ManifestDatabase
    {
        return $this->database ??= new ManifestDatabase($this->dind);
    }

    /**
     * The decision a generated compose file is rendered from. Every generating strategy goes through here,
     * so none can ship a service the account's own `env_vars` do not reach ({@see ComposeEnvironment}).
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function composeDecision(array $decision): array
    {
        $moved = ComposeEnvironment::movedToSidecars($decision, $this->secrets()->userEnvVars());
        if ($moved !== []) {
            $this->dind->shell()->logger()?->info(
                'Your '.implode(', ', $moved).' names a datastore on the app\'s own host, where nothing answers inside its '
                .'container: the app is given the address of the one the engine started for that value instead'
            );
        }
        $decision = ComposeEnvironment::layer(
            ComposeEnvironment::withApiAccess(
                ComposeEnvironment::withInstanceSecret($decision, $this->secrets()->instanceSecret()),
                (new ApiAccess($this->dind->system()))->envFor($this->dind->userModel())
            ),
            $this->appConfig?->env() ?? [],
            $this->secrets()->userEnvVars()
        );
        $decision = ComposeEnvironment::withPublicAddress($decision, $this->dind->publicAppUrl());

        return $this->withDatabaseHostPinned(ComposeEnvironment::withMailRelay($decision, $this->mailRelay()));
    }

    /**
     * The server's mail relay, empty when there is no engine host to ask (a unit test) or no
     * address it can name.
     *
     * @return array<string, string>
     */
    protected function mailRelay(): array
    {
        try {
            return $this->dind->system()->exim()->relayEnvironment();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Pin the engine's database hosts, and its internal API name, whenever the app's env names one (a hand-set
     * `DB_HOST`, say): the nested Docker resolves none of the engine's names.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function withDatabaseHostPinned(array $decision): array
    {
        $decision = $this->withHostPinned(
            $decision,
            $this->engineHostname(AppDatabase::hostname(...)),
            fn (): array => AppDatabase::extraHosts($this->dind)
        );

        $decision = $this->withHostPinned(
            $decision,
            $this->engineHostname(Pgsql::hostname(...)),
            fn (): array => PgsqlHostPin::extraHosts($this->dind)
        );

        return $this->withHostPinned(
            $decision,
            LocalApiCertificate::NAME,
            fn (): array => array_filter([LocalApiCertificate::hostEntryFor($this->dind->system(), $this->dind->username())])
        );
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  callable(): list<string>  $extraHosts
     * @return array<string, mixed>
     */
    private function withHostPinned(array $decision, ?string $host, callable $extraHosts): array
    {
        if ($host === null) {
            return $decision;
        }
        $env = is_array($decision['env'] ?? null) ? $decision['env'] : [];
        $named = array_filter($env, static fn (mixed $value): bool => is_string($value) && str_contains($value, $host));
        if ($named === []) {
            return $decision;
        }
        $pins = $extraHosts();
        if ($pins === []) {
            return $decision;
        }
        $existing = ComposeValues::stringList($decision['extra_hosts'] ?? null);
        $decision['extra_hosts'] = $this->oneEntryPerHostName([...$existing, ...$pins]);

        return $decision;
    }

    /**
     * Null when no container is bound to resolve it (a unit test).
     *
     * @param  callable(): string  $hostname
     */
    private function engineHostname(callable $hostname): ?string
    {
        try {
            return $hostname();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The first entry for each host name wins, so a strategy's own pin listed first is kept.
     *
     * @param  list<string>  $entries  `name:address` pairs
     * @return list<string>
     */
    private function oneEntryPerHostName(array $entries): array
    {
        $byHost = [];
        foreach ($entries as $entry) {
            $name = strtolower((string) strstr($entry, ':', true));
            $byHost[$name] ??= $entry;
        }

        return array_values($byHost);
    }

    /**
     * The project's own `.env` and `.env.example`, null when absent: what
     * {@see PublicUrlEnvironment::pathPrefixKeysIn()} reads.
     *
     * @return list<?string>
     */
    public function projectEnvFiles(string $projectDir): array
    {
        return [
            $this->dind->projectTree()->readIn($projectDir, '.env'),
            $this->dind->projectTree()->readIn($projectDir, '.env.example'),
        ];
    }

    /**
     * The decision for a service the engine generates, told which URL keys
     * the project uses as a sub-path ({@see FrameworkService}).
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function withPathPrefixKeys(array $decision, string $projectDir): array
    {
        $keys = PublicUrlEnvironment::pathPrefixKeysIn($this->projectEnvFiles($projectDir));

        return $keys === [] ? $decision : ['path_prefix_keys' => $keys] + $decision;
    }

    private function appConfigBootstrap(): AppConfigBootstrap
    {
        return $this->bootstrap ??= new AppConfigBootstrap($this->dind);
    }

    private function userCompose(): UserComposeStrategy
    {
        return $this->userCompose ??= new UserComposeStrategy($this->dind);
    }

    /**
     * Once `.env` is final: keep the engine's files out of a repository
     * Dockerfile's build context.
     *
     * @param  array<string, mixed>  $decision
     */
    public function keepEngineFilesOutOfBuildContext(array $decision, string $projectDir, ?string $chown): void
    {
        $strategy = $decision['strategy'] ?? null;
        if ($strategy === Strategies::DOCKERFILE) {
            $this->dockerfile()->keepEngineFilesOutOfContext($decision, $projectDir, $chown);
        } elseif ($strategy === Strategies::COMPOSE || $strategy === Strategies::PAEMD) {
            $this->userCompose()->keepEngineFilesOutOfContext($projectDir, $chown);
        }
    }

    private function dockerfile(): DockerfileStrategy
    {
        return $this->dockerfile ??= new DockerfileStrategy($this->dind);
    }

    public function ruby(): RubyStrategy
    {
        return $this->ruby ??= new RubyStrategy($this->dind);
    }

    private function php(): PhpStrategy
    {
        return $this->php ??= new PhpStrategy($this->dind);
    }

    private function framework(): FrameworkStrategy
    {
        return $this->framework ??= new FrameworkStrategy($this->dind);
    }

    /** {@see FrameworkStrategy::serveBuilt()}: the serving side of the host build that just ran. */
    public function serveBuilt(?ServePlan $plan): void
    {
        $this->framework()->serveBuilt($plan);
    }

    public function railpack(): RailpackStrategy
    {
        return $this->railpack ??= new RailpackStrategy($this->dind);
    }

    /**
     * Everything the project's app config does to the checkout, before anything
     * is detected. See {@see AppConfigBootstrap}.
     */
    public function bootstrap(?AppConfig $appConfig, string $projectDir, ?string $chown): void
    {
        $this->userCompose()->noteRepositoryOverride($projectDir);
        $this->appConfigBootstrap()->run($appConfig, $projectDir, $chown);
    }

    /**
     * Write the build definition for the detected strategy. A compose (or PAEMD, an app config's own compose stack)
     * runs prepare at its own point; every other runs it first, as it may write the very files the generator reads.
     *
     * @param array{
     *   strategy: string,
     *   label: string,
     *   compose_path: ?string,
     *   dockerfile: ?string,
     *   port_hint: ?int,
     *   runtime: ?string,
     * } $decision
     */
    public function apply(
        array $decision,
        ?AppConfig $appConfig,
        string $projectDir,
        ?string $chown,
        string $sourceLabel
    ): void {
        $strategy = $decision['strategy'];
        $this->appConfig = $appConfig;

        if ($strategy === Strategies::COMPOSE || $strategy === Strategies::PAEMD) {
            $this->userCompose()->apply($decision, $appConfig, $projectDir, $chown, $sourceLabel);

            return;
        }

        $this->prepare()->run($projectDir, $this->prepare()->manifestFor($decision, $appConfig), $appConfig);

        if ($this->appliedBuildStrategy($strategy, $decision, $appConfig, $projectDir, $chown, $sourceLabel)) {
            return;
        }

        if ($strategy === Strategies::STATIC) {
            $this->writeStaticSite($decision, $projectDir, $chown);

            return;
        }

        $this->railpack()->applyFallback($projectDir, $chown, $sourceLabel);
    }

    /**
     * Whether a writer of the strategy's own took it; a static site and the fallback are left to apply().
     *
     * @param  array<string, mixed>  $decision
     */
    private function appliedBuildStrategy(string $strategy, array $decision, ?AppConfig $appConfig, string $projectDir, ?string $chown, string $sourceLabel): bool
    {
        if ($strategy === Strategies::DOCKERFILE) {
            $this->dockerfile()->apply($decision, $projectDir, $chown);

            return true;
        }

        if ($strategy === Strategies::RAILS || $strategy === Strategies::RUBY) {
            $this->ruby()->apply($decision, $projectDir, $chown, $appConfig);

            return true;
        }

        if ($strategy === Strategies::LARAVEL || $strategy === Strategies::PHP) {
            $this->php()->apply($projectDir, $chown, $strategy === Strategies::LARAVEL, $appConfig, $decision);

            return true;
        }

        return $this->appliedGeneratedOrRailpack($strategy, $decision, $appConfig, $projectDir, $chown, $sourceLabel);
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function appliedGeneratedOrRailpack(string $strategy, array $decision, ?AppConfig $appConfig, string $projectDir, ?string $chown, string $sourceLabel): bool
    {
        if (Strategies::isGenerated($strategy)) {
            $this->framework()->apply($decision, $projectDir, $chown, $appConfig);

            return true;
        }

        if ($strategy === Strategies::RAILPACK) {
            $this->railpack()->applyRailpackOrFallback($projectDir, $chown, $sourceLabel);

            return true;
        }

        return false;
    }

    /**
     * A site with no build step: nginx serving the document detection picked to answer `/`,
     * which is not always index.html.
     *
     * @param  array<string, mixed>  $decision
     */
    private function writeStaticSite(array $decision, string $projectDir, ?string $chown): void
    {
        $this->dind->composeWriter()->writeStaticNginxConf(
            $projectDir,
            is_string($decision['static_index'] ?? null) ? $decision['static_index'] : null,
            $chown
        );
        $this->dind->composeWriter()->writeGeneratedCompose(
            $projectDir,
            DeployCompose::staticNginx(),
            $chown
        );
    }

    /**
     * The app config's override is hardened before the strategy and the final `.env` are known; what they make
     * it reach is taken out once they are.
     */
    public function hardenOverrideWithFinalEnvironment(?string $chown): void
    {
        $override = $this->dind->userAppComposeOverridePath();
        $fs = $this->dind->system()->filesystem();
        if (! $fs->fileExists($override)) {
            return;
        }
        $fs->assertNotSymlink($override);
        $user = $this->dind->userModel();
        $hardened = ComposeOverride::harden(
            $fs->fileGetContents($override),
            null,
            $this->dind->environment()->forInterpolation(),
            $user->username,
            $this->dind->userAppDirPath(),
            $user->effectiveMemoryLimit(),
        );
        if ($hardened['yaml'] === null || $hardened['removed'] === []) {
            return;
        }
        foreach ($hardened['removed'] as $what) {
            $this->dind->shell()->logger()?->warn(
                "Removed from the app config's compose override, not allowed in hosting: {$what}"
            );
        }
        $fs->writeFileReplacingPath($override, $hardened['yaml'], $chown, '644');
    }

    /**
     * An app config's override may name a service the run file no longer has,
     * with nothing to build it from; compose would refuse the whole project.
     */
    public function dropUndefinedOverrideServices(?string $chown): void
    {
        $override = $this->dind->userAppComposeOverridePath();
        $fs = $this->dind->system()->filesystem();
        if (! $fs->fileExists($override)) {
            return;
        }
        $fs->assertNotSymlink($override);
        $defined = $this->servicesDefinedOutside($override);
        $trimmed = ComposeOverride::withoutUndefinedServices($fs->fileGetContents($override), $defined);
        if ($trimmed['dropped'] === [] || $trimmed['yaml'] === null) {
            return;
        }
        foreach ($trimmed['dropped'] as $name) {
            $this->dind->shell()->logger()?->warn(
                "Not layering service {$name} from the app config's compose override: the application has no such service, and the override gives it no image or build"
            );
        }
        $fs->writeFileReplacingPath($override, $trimmed['yaml'], $chown, '644');
    }

    /**
     * Service names declared by the account's compose files other than the override.
     *
     * @return list<string>
     */
    private function servicesDefinedOutside(string $override): array
    {
        $fs = $this->dind->system()->filesystem();
        $defined = [];
        foreach ($this->dind->userAppComposeFiles() as $file) {
            if ($file === $override || ! $fs->fileExists($file)) {
                continue;
            }
            $services = ComposeYaml::parse($fs->fileGetContents($file))['services'] ?? null;
            foreach (is_array($services) ? array_keys($services) : [] as $name) {
                $defined[] = (string) $name;
            }
        }

        return $defined;
    }

    /**
     * Rails 6+ Host Authorization blocks the configured public vhost when the
     * app keeps a host whitelist. Drop a tiny initializer that adds it.
     */
    public function installRailsHostInitializer(string $projectDir, ?string $chown): void
    {
        $this->ruby()->installHostInitializer($projectDir, $chown);
    }

    /**
     * Re-normalize the project's own compose file into the run file, and nothing else: called before
     * `up`/`pull` on a compose-strategy project so the client's edit takes effect.
     */
    public function refreshComposeRunFile(string $projectDir, ?string $chown): void
    {
        $this->userCompose()->refreshRunFile($projectDir, $chown);
    }
}
