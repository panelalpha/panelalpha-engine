<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\ComposeDotEnv;
use App\Lib\Deploy\Compose\ComposeEnvironment;
use App\Lib\Deploy\Compose\ComposeInterpolation;
use App\Lib\Deploy\Compose\ComposePlaceholders;
use App\Lib\Deploy\Compose\ComposeRequiredEnv;
use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\NestedCompose;
use App\Lib\Deploy\Compose\PublicUrlEnvironment;
use App\Lib\Deploy\Compose\RunFileEscapes;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Env\ComposeEnvFiles;
use App\Lib\Deploy\Env\EnvTemplates;
use App\Lib\Deploy\Env\TemplateSecretHints;
use App\Lib\Deploy\EnvFile;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Project\ApiAccess;
use App\Models\User;
use App\System\Privileged;
use App\System\Project\Dind as DindProject;
use App\System\Project\Dind\Source\GitRepository;

/**
 * The .env files of a deploy: `.env.default` the base the project shipped, `.env` what the container reads, and
 * `.env.panelalpha` the engine's: generated secrets, and env_vars when a tracked `.env` stays as committed.
 */
class ProjectEnvironment
{
    /** Project detail: the env_vars keys the last deploy merged into .env. */
    private const MERGED_OVERRIDES = 'env_override_keys';

    /** Project detail: the env_vars keys the app service receives outside .env, from `.env.panelalpha` or its own `environment:`. */
    private const SERVICE_KEYS = 'env_service_keys';

    /** Project detail: the app config's `env:` keys the last deploy merged into a compose project's .env. */
    private const APP_CONFIG_KEYS = 'env_app_config_keys';

    /** Mode of files that can hold generated secrets: ~/project is traversable by every uid. */
    private const OWNER_ONLY = '600';

    /**
     * Mode of a new nested `.env` copy, generated secrets or not: an image may COPY it and read it as a
     * non-root user. No other account reaches it: homes are chrooted, containers mount only their own.
     */
    private const NEW_NESTED_COPY = 0644;

    /**
     * Variables the image or Docker sets for the process itself. A template lists them to document what the app reads
     * (`PATH=` in cookout's); empty through `env_file:`, `PATH` leaves runc no `docker-entrypoint.sh` to find.
     */
    private const PROCESS_VARIABLES = ['PATH', 'HOME', 'HOSTNAME', 'USER', 'SHELL', 'PWD', 'TMPDIR', 'LD_LIBRARY_PATH'];

    /** What the compose client runs with that is the same on every run and names no path outside the project. */
    private const KNOWN_CLIENT_VARIABLES = ['PWD', 'USER', 'LOGNAME'];

    private DindProject $dind;

    public function __construct(DindProject $dind)
    {
        $this->dind = $dind;
    }

    /**
     * Write .env.default from the current base, then merge the account's non-empty env_vars
     * (an empty one keeps the base) over it, the env_vars winning over generated values. A project running its own
     * compose file gets the app config's `env:` the same way, under the env_vars.
     *
     * @param  ?string  $composePath  the compose file detection chose, when it is not at the root
     */
    public function apply(?string $composePath = null): void
    {
        $user = $this->dind->userModel();
        $fs = $this->dind->system()->filesystem();
        $projectDir = $this->dind->userAppDirPath();
        $envPath = "{$projectDir}/.env";
        $exampleName = EnvTemplates::first(static fn (string $name): bool => $fs->fileExists("{$projectDir}/{$name}")) ?? '.env.example';
        $defaultPath = "{$projectDir}/.env.default";
        $chown = $user->getChownString();
        $logger = $this->dind->shell()->logger();
        $overrides = self::accountValues($user, $logger);
        $declared = array_diff_key($this->appConfigValues(), $overrides);
        $values = array_merge($declared, $overrides);
        $this->syncRunFileEnvSource(false);

        [$baseContents, $source, $removed] = $this->baseEnv($user, $projectDir, $exampleName, $values, $logger);
        [$baseContents, $keyAdded] = $this->withLaravelAppKey($user, $baseContents, $source, $values, $logger);
        [$baseContents, $requiredUrls, $generated] = $this->withComposeRequiredValues($baseContents, $values, $logger);
        if ($source === 'after-clone') {
            $generated += $this->secretsTheEnvLacks((string) $baseContents, "{$projectDir}/{$exampleName}", $exampleName, $values, $logger);
        }
        if ($baseContents !== null) {
            $fs->writeFileReplacingPath($defaultPath, $baseContents, $chown, self::OWNER_ONLY);
        }

        [$tracked, $services] = $this->writeEngineEnv($user, $values, $generated, $projectDir, $chown);

        if ($tracked) {
            $this->keepTrackedEnv($user, $overrides, $declared, $services, $projectDir, $chown, $logger);
        } elseif ($values !== []) {
            $this->mergeOverridesIntoEnv($user, $baseContents, $overrides, $declared, $projectDir, $composePath, $chown, $logger);
        } else {
            $this->useDefaultEnv($user, $baseContents, $source, $removed, $keyAdded, $requiredUrls, $envPath, $projectDir, $composePath, $chown, $logger);
        }
        $this->keepEnvReadableByCompose($projectDir, $chown, $logger);
    }

    /**
     * Compose refuses an env file with a line that is not KEY=VALUE (an INI `; comment`, a shell `unset A`) and starts
     * nothing, whatever the stack. Those lines are commented out: in `.env` itself when the repository does not track it,
     * else in {@see EngineArtifacts::ENV_COMPOSE}, which Compose reads in its place, so the committed `.env` stays as it
     * is for the app and for git.
     */
    private function keepEnvReadableByCompose(string $projectDir, ?string $chown, ?DeployLogger $logger): void
    {
        $fs = $this->dind->system()->filesystem();
        $envPath = "{$projectDir}/.env";
        $contents = $fs->fileExists($envPath) ? EnvFile::asUtf8((string) $fs->fileGetContents($envPath)) : null;
        [$readable, $lines] = $contents === null ? ['', []] : EnvFile::withoutComposeRejectedLines($contents);
        $tracked = $lines !== [] && $this->envIsTracked();
        if ($lines !== [] && ! $tracked) {
            $this->writeEnv($envPath, $readable, $chown);
            self::logComposeRejectedLines('.env', $lines, '', $logger);
        }
        $copyPath = $projectDir.'/'.EngineArtifacts::ENV_COMPOSE;
        if (! $tracked) {
            if ($fs->fileExists($copyPath)) {
                $this->dind->system()->exec(Privileged::files()->removeIfExists($copyPath));
            }

            return;
        }
        $fs->writeFileReplacingPath($copyPath, $readable, $chown, self::OWNER_ONLY);
        $this->syncRunFileEnvSource(true);
        self::logComposeRejectedLines(
            '.env',
            $lines,
            ' in '.EngineArtifacts::ENV_COMPOSE.', which Compose reads in its place; the repository tracks .env, so it is left as committed',
            $logger
        );
    }

    /**
     * Point the run files' `env_file:` entries at {@see EngineArtifacts::ENV_COMPOSE} in place of `.env`, or back.
     * Back first on every apply, so what reads the run file for `.env` finds it.
     */
    private function syncRunFileEnvSource(bool $readCopy): void
    {
        $fs = $this->dind->system()->filesystem();
        $paths = array_unique([
            $this->dind->userAppComposeFilePath(),
            $this->dind->userAppComposeOverridePath(),
            $this->dind->userAppDirPath().'/'.EngineArtifacts::RUN_CLIENT_OVERRIDE,
        ]);
        foreach ($paths as $path) {
            if (! $fs->fileExists($path)) {
                continue;
            }
            $fs->assertNotSymlink($path);
            $raw = (string) $fs->fileGetContents($path);
            $compose = ComposeYaml::parse($raw);
            if ($compose === null) {
                continue;
            }
            [$updated, $changed] = $readCopy
                ? ComposeEnvFiles::renamed($compose, '.env', EngineArtifacts::ENV_COMPOSE)
                : ComposeEnvFiles::renamed($compose, EngineArtifacts::ENV_COMPOSE, '.env');
            if ($changed) {
                $fs->writeFileReplacingPath(
                    $path,
                    ComposeYaml::dump($updated, $raw, 6, 2),
                    $this->dind->userModel()->getChownString(),
                    EngineArtifacts::RUN_COMPOSE_MODE
                );
            }
        }
    }

    /**
     * The overrides go to `.env.panelalpha` too when `.env` cannot carry them: tracked, followed by another file, or not
     * loaded at all by a recipe's compose file ({@see runsRecipeCompose()}).
     *
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $generated
     * @return array{0: bool, 1: list<string>} whether `.env` is tracked, the services that load `.env.panelalpha`
     */
    private function writeEngineEnv(User $user, array $overrides, array $generated, string $projectDir, ?string $chown): array
    {
        $tracked = $overrides !== [] && $this->envIsTracked();
        $outranking = $overrides === [] || $tracked ? [] : $this->servicesOutrankingEnv();
        $services = $this->writeEngineValues(
            $this->mailRelay()
                + (new ApiAccess($this->dind->system()))->envFor($user)
                + ($tracked || $outranking !== [] || $this->runsRecipeCompose($projectDir) ? $overrides + $generated : $generated),
            $projectDir,
            $chown
        );
        self::logOverridesOutrankingEnv($outranking, $this->dind->shell()->logger());

        return [$tracked, $services];
    }

    /**
     * The run file's services that load an env file after `.env`, which would win over a value merged into it.
     *
     * @return list<string>
     */
    private function servicesOutrankingEnv(): array
    {
        $compose = $this->runFile();

        return $compose === null ? [] : ComposeEnvFiles::outrankingEnv($compose, '.env', EngineArtifacts::ENV_OVERRIDES);
    }

    /** @param list<string> $services */
    private static function logOverridesOutrankingEnv(array $services, ?DeployLogger $logger): void
    {
        if ($services !== []) {
            $logger?->info(
                'Also set the environment variables in '.EngineArtifacts::ENV_OVERRIDES
                .', loaded after the env files that follow .env in: '.implode(', ', $services)
            );
        }
    }

    /**
     * A recipe's compose file replaces the repository's: its app service loads `.env.panelalpha` rather than the
     * `.env` seeded from the repository's template ({@see Strategy\UserComposeStrategy}), so the env_vars go there too.
     */
    protected function runsRecipeCompose(string $projectDir): bool
    {
        return $this->usesComposeStrategy()
            && $this->dind->system()->filesystem()->fileExists($projectDir.'/'.EngineArtifacts::APP_CONFIG_COMPOSE);
    }

    /**
     * The server's mail relay for a project whose compose file is its own: the engine sets it in
     * `.env.panelalpha`, which the generated file of every other project already carries.
     *
     * @return array<string, string>
     */
    protected function mailRelay(): array
    {
        if (! $this->usesComposeStrategy()) {
            return [];
        }

        try {
            return $this->dind->system()->exim()->relayEnvironment();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  list<string>  $removed
     * @param  array<string, string>  $requiredUrls
     */
    private function useDefaultEnv(
        User $user,
        ?string $baseContents,
        string $source,
        array $removed,
        bool $keyAdded,
        array $requiredUrls,
        string $envPath,
        string $projectDir,
        ?string $composePath,
        ?string $chown,
        ?DeployLogger $logger
    ): void {
        if ($baseContents !== null && $this->baseEnvNeedsWriting($envPath, $removed !== [] || $keyAdded, $requiredUrls !== [])) {
            $this->writeEnv($envPath, $baseContents, $chown);
        }
        $this->materializeNestedEnvExamples($projectDir, $chown);
        $this->withNestedComposeEnv($projectDir, $composePath, $chown);
        $logger?->info("Using default environment variables (source: {$source})");
        self::recordOverrides($user, false, []);
    }

    /**
     * The app config's `env:`, for a project whose compose file is its own: a generated one has it in `environment:`.
     *
     * @return array<string, string>
     */
    private function appConfigValues(): array
    {
        return $this->usesComposeStrategy() ? (new AppConfigEnvironment($this->dind))->values() : [];
    }

    /**
     * The account's env_vars, without the names it cannot set: a `PATH` in `.env`, which the service loads, replaced
     * the image's own and its commands were not found.
     *
     * @return array<string, string>
     */
    private static function accountValues(User $user, ?DeployLogger $logger): array
    {
        $values = self::nonEmptyValues($user->getEnvVars());
        $kept = array_diff_key($values, array_flip(ComposeEnvironment::ACCOUNT_RESERVED));
        $left = array_keys(array_diff_key($values, $kept));
        if ($left !== []) {
            $logger?->warn('Left to the image, so its own commands are found: '.implode(', ', $left));
        }

        return $kept;
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function nonEmptyValues(array $values): array
    {
        return array_filter($values, static fn ($value): bool => $value !== '');
    }

    /**
     * The base `.env`: the one the checkout has, else one made from the env template, else none.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: ?string, 1: string, 2: list<string>} contents, its source, the keys no longer overridden
     */
    private function baseEnv(User $user, string $projectDir, string $exampleName, array $overrides, ?DeployLogger $logger): array
    {
        $envPath = "{$projectDir}/.env";
        $example = $this->readExampleWithoutEnv($envPath, "{$projectDir}/{$exampleName}", $exampleName, $logger);
        if ($this->dind->system()->filesystem()->fileExists($envPath)) {
            [$contents, $removed] = $this->baseFromSurvivingEnv($user, $envPath, "{$projectDir}/.env.default", $overrides, $logger);

            return [$contents, 'after-clone', $removed];
        }
        if ($example !== null) {
            return [$this->baseFromExample($example, $exampleName, $overrides, $logger), $exampleName, []];
        }

        return [null, 'none', []];
    }

    /**
     * The app's own secrets the template names and a committed `.env` lacks, generated; not for a project's own compose file.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function secretsTheEnvLacks(string $contents, string $examplePath, string $exampleName, array $overrides, ?DeployLogger $logger): array
    {
        $fs = $this->dind->system()->filesystem();
        if ($this->usesComposeStrategy() || ! $fs->fileExists($examplePath)) {
            return [];
        }
        $example = EnvFile::asUtf8((string) $fs->fileGetContents($examplePath));
        if ($example === null) {
            return [];
        }

        $present = $overrides;
        foreach (EnvFile::parse($contents) as $row) {
            $present[self::variableKey($row)] = '';
        }
        $seed = $this->secretSeed();
        $secrets = [];
        foreach (EnvFile::parse($example) as $row) {
            $key = self::variableKey($row);
            if ($key === '' || $key === 'APP_KEY' || array_key_exists($key, $present) || ! ComposePlaceholders::isOwnSecretKey($key)) {
                continue;
            }
            $secrets[$key] = ComposePlaceholders::publishedSecret($key, $seed, (string) ($row['value'] ?? ''));
        }
        if ($secrets !== []) {
            $logger?->info("Generated what {$exampleName} names as a secret and the committed .env leaves out: ".implode(', ', array_keys($secrets)));
        }

        return $secrets;
    }

    /**
     * The env template's contents, when there is no `.env` to start from; null when it is
     * not text Docker Compose can read.
     */
    private function readExampleWithoutEnv(string $envPath, string $examplePath, string $exampleName, ?DeployLogger $logger): ?string
    {
        $fs = $this->dind->system()->filesystem();
        if ($fs->fileExists($envPath) || ! $fs->fileExists($examplePath)) {
            return null;
        }

        $example = EnvFile::asUtf8((string) $fs->fileGetContents($examplePath));
        if ($example === null) {
            $logger?->warn("Ignored {$exampleName}: it is not a text file Docker Compose can read (NUL bytes in an unrecognised encoding)");
        }

        return $example;
    }

    /**
     * A `.env` that survives redeploys (archive, upload) still holds the overrides merged last
     * time: back to the base first, so one removed since is gone and .env.default stays the base.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: string, 1: list<string>} the base, the keys no longer overridden
     */
    private function baseFromSurvivingEnv(User $user, string $envPath, string $defaultPath, array $overrides, ?DeployLogger $logger): array
    {
        $fs = $this->dind->system()->filesystem();
        $contents = $fs->fileGetContents($envPath);
        [$contents, $restored] = self::withoutMergedOverrides(
            (string) $contents,
            $fs->fileExists($defaultPath) ? (string) $fs->fileGetContents($defaultPath) : '',
            [...self::mergedOverrideKeys($user), ...self::keysIn($user, self::APP_CONFIG_KEYS)]
        );
        $removed = array_values(array_diff($restored, array_keys($overrides)));
        if ($removed !== []) {
            $logger?->info('No longer set as environment variables, so put back to the base .env: '.implode(', ', $removed));
        }

        return [$contents, $removed];
    }

    /**
     * The env template made into a base `.env`: its published secrets replaced, and what
     * the compose file, the account's address or the image answer better taken out or filled.
     *
     * @param  array<string, string>  $overrides
     */
    private function baseFromExample(string $example, string $exampleName, array $overrides, ?DeployLogger $logger): string
    {
        [$contents, $replaced, $shaped] = $this->withTemplateSecretsReplaced($example, $overrides);
        foreach ($replaced as $key) {
            $logger?->info("Replaced the published placeholder in {$key} from {$exampleName} with a generated secret");
        }
        self::logShapedSecrets($shaped, $exampleName, $logger);
        [$contents, $filled] = self::withBlankOwnSecretsFilled($contents, $this->secretSeed(), $overrides);
        if ($filled !== []) {
            $logger?->info("Generated the app's own signing secrets {$exampleName} leaves empty: ".implode(', ', $filled));
        }
        $contents = $this->withoutComposeDefaultedKeys($contents);
        $contents = $this->fillPublicUrlBlanks($contents, $exampleName, $overrides, $logger);
        [$contents, $blanks] = self::withoutTemplatePlaceholders($contents, $overrides);
        if ($blanks !== []) {
            $logger?->info(
                "Left to the image, which sets them: {$exampleName} had blanks to fill in for "
                .implode(', ', $blanks)
            );
        }

        return self::withoutComposeRejectedLines($contents, $exampleName, $logger);
    }

    /**
     * A template's APP_KEY, the secrets its comments describe ({@see TemplateSecretHints}) and its published
     * signing keys, replaced with values seeded per account.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: string, 1: list<string>, 2: array<string, string>} contents, the published keys replaced,
     *                                                                     key => the format its comment asked for
     */
    private function withTemplateSecretsReplaced(string $contents, array $overrides = []): array
    {
        $seed = $this->secretSeed();
        [$contents, $shaped] = TemplateSecretHints::fill(
            self::withGeneratedSecrets($contents, $seed),
            $seed,
            $overrides
        );

        return [...self::withoutPublishedSecrets($contents, $seed, $overrides), $shaped];
    }

    /**
     * @param  array<string, string>  $shaped
     */
    private static function logShapedSecrets(array $shaped, string $template, ?DeployLogger $logger): void
    {
        foreach ($shaped as $key => $format) {
            $logger?->info("Generated {$key} as {$template} describes it ({$format})");
        }
    }

    /**
     * The account's address in the template's blank public-URL keys. The address is a
     * lookup, so it is asked for only when there is a blank to fill.
     *
     * @param  array<string, string>  $overrides
     */
    private function fillPublicUrlBlanks(string $contents, string $exampleName, array $overrides, ?DeployLogger $logger): string
    {
        if (self::blankPublicUrlKeys($contents, $overrides) === []) {
            return $contents;
        }

        [$contents, $urls] = self::withPublicUrlBlanksFilled(
            $contents,
            $this->dind->publicAppUrl(),
            $overrides
        );
        if ($urls !== []) {
            $logger?->info("Filled the blank public-URL keys in {$exampleName} with this account's address: ".implode(', ', $urls));
        }

        return $contents;
    }

    /**
     * A generated APP_KEY for a Laravel `.env` that has none: key:generate only rewrites an
     * existing line. A `.env` the repository tracks is left as committed.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: ?string, 1: bool} contents, whether the key was added
     */
    private function withLaravelAppKey(User $user, ?string $contents, string $source, array $overrides, ?DeployLogger $logger): array
    {
        if ($user->getDeployStrategy() !== Strategies::LARAVEL
            || isset($overrides['APP_KEY'])
            || ($source === 'after-clone' && $this->envIsTracked())
        ) {
            return [$contents, false];
        }

        [$contents, $keyAdded] = self::withAppKeyLine($contents, $this->secretSeed());
        if ($keyAdded) {
            $logger?->info('Added a generated APP_KEY to .env: it had none, and artisan key:generate only fills an existing line');
        }

        return [$contents, $keyAdded];
    }

    /**
     * What the compose file requires and nothing set: its public URL goes into the base, secrets to `.env.panelalpha`,
     * as a non-empty `.env` stays in the build context and an image copying that into a docroot serves it.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: ?string, 1: array<string, string>, 2: array<string, string>} contents, the URL keys set, the generated secrets
     */
    private function withComposeRequiredValues(?string $contents, array $overrides, ?DeployLogger $logger): array
    {
        $required = $this->composeRequiredValues($contents, $overrides);
        $requiredUrls = array_filter($required, ComposePlaceholders::isRequiredOwnUrlKey(...), ARRAY_FILTER_USE_KEY);
        $requiredEmails = array_filter($required, ComposePlaceholders::isRequiredEmailKey(...), ARRAY_FILTER_USE_KEY);
        $generated = array_diff_key($required, $requiredUrls);
        if ($requiredUrls !== []) {
            $contents = EnvFile::merge($contents ?? '', $requiredUrls);
        }
        $announce = $this->dind->strategy()->secrets()->notYetAnnounced(
            array_map('strval', array_keys(array_diff_key($generated, $requiredEmails)))
        );
        if ($announce !== []) {
            $logger?->info(
                'This project\'s compose file needs values nobody set. '
                .'Generated them for this account, in '.EngineArtifacts::ENV_OVERRIDES.': '.implode(', ', $announce)
            );
        }
        $announceEmails = $this->dind->strategy()->secrets()->notYetAnnounced(array_map('strval', array_keys($requiredEmails)));
        if ($announceEmails !== []) {
            $logger?->info(
                'This project needs an e-mail address nobody set. Generated one for this account, in '
                .EngineArtifacts::ENV_OVERRIDES.': '.implode(', ', $announceEmails)
                .' (set it as a project env var to use your own)'
            );
        }
        if ($requiredUrls !== []) {
            $logger?->info('Pointed the application address at its public URL: '.implode(', ', array_keys($requiredUrls)));
        }

        return [$contents, $requiredUrls, $generated];
    }

    /**
     * Write `.env.panelalpha`, read only by compose inside the account, or remove one an earlier
     * deploy left, which would otherwise keep reapplying values removed since.
     *
     * @param  array<string, string>  $values
     * @return list<string> the services that load it
     */
    private function writeEngineValues(array $values, string $projectDir, ?string $chown): array
    {
        $system = $this->dind->system();
        $fs = $system->filesystem();
        $path = $projectDir.'/'.EngineArtifacts::ENV_OVERRIDES;
        if ($values !== []) {
            $fs->writeFileReplacingPath($path, EnvFile::merge('', $values), $chown, self::OWNER_ONLY);

            return $this->syncRunFileEnvOverrides(true);
        }

        if ($fs->fileExists($path)) {
            $system->exec(Privileged::files()->removeIfExists($path));
        }
        $this->syncRunFileEnvOverrides(false);

        return [];
    }

    /**
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $declared  the app config's `env:`, under the overrides
     * @param  list<string>  $services
     */
    private function keepTrackedEnv(User $user, array $overrides, array $declared, array $services, string $projectDir, ?string $chown, ?DeployLogger $logger): void
    {
        $keys = array_keys($overrides);
        $loadedBy = ' from '.EngineArtifacts::ENV_OVERRIDES
            .($services === [] ? '' : ', loaded after .env by: '.implode(', ', $services));
        $logger?->info('The repository tracks .env, so it is left as committed.'.($keys === []
            ? ''
            : ' Using user-provided environment variables ('.count($keys).' keys)'.$loadedBy.': '.implode(', ', $keys)));
        self::logAppConfigKeys($declared, $loadedBy, $logger);
        $logger?->warn(
            'Code that reads .env from disk will not see these overrides, including build-time readers '
            .'such as Vite or Next.js. Only the container environment carries them.'
        );
        $this->materializeNestedEnvExamples($projectDir, $chown);
        self::recordOverrides($user, $keys !== [], [], $services === [] ? [] : $keys);
    }

    /**
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $declared  the app config's `env:`, under the overrides
     */
    private function mergeOverridesIntoEnv(User $user, ?string $baseContents, array $overrides, array $declared, string $projectDir, ?string $composePath, ?string $chown, ?DeployLogger $logger): void
    {
        $envPath = "{$projectDir}/.env";
        $this->writeEnv($envPath, EnvFile::merge($baseContents ?? '', array_merge($declared, $overrides)), $chown);
        $keys = array_keys($overrides);
        if ($keys !== []) {
            $logger?->info('Using user-provided environment variables ('.count($keys).' keys overridden): '.implode(', ', $keys));
        }
        self::logAppConfigKeys($declared, ' in .env', $logger);
        $this->materializeNestedEnvExamples($projectDir, $chown);
        $this->withNestedComposeEnv($projectDir, $composePath, $chown);
        self::recordOverrides($user, $keys !== [], $keys, [], array_keys($declared));
    }

    /** @param array<string, string> $declared */
    private static function logAppConfigKeys(array $declared, string $where, ?DeployLogger $logger): void
    {
        if ($declared !== []) {
            $logger?->info("Using the app config's env: (".count($declared).' keys)'.$where.': '.implode(', ', array_keys($declared)));
        }
    }

    /** Whether the base must replace `.env`: missing, changed above, or given its own URL while untracked. */
    private function baseEnvNeedsWriting(string $envPath, bool $baseChanged, bool $urlsAdded): bool
    {
        return ! $this->dind->system()->filesystem()->fileExists($envPath)
            || $baseChanged
            || ($urlsAdded && ! $this->envIsTracked());
    }

    /**
     * @param  list<string>  $mergedKeys
     * @param  list<string>  $serviceKeys
     * @param  list<string>  $appConfigKeys
     */
    private static function recordOverrides(User $user, bool $used, array $mergedKeys, array $serviceKeys = [], array $appConfigKeys = []): void
    {
        $user->setDetails([
            'used_custom_env_vars' => $used,
            self::MERGED_OVERRIDES => $mergedKeys,
            self::SERVICE_KEYS => $serviceKeys,
            self::APP_CONFIG_KEYS => $appConfigKeys,
        ]);
        $user->save();
    }

    /**
     * The generated run file sets these in the app service's `environment:`, besides what .env carries.
     *
     * @param  list<string>  $keys
     */
    public static function recordServiceKeys(User $user, array $keys): void
    {
        $user->setDetails([self::SERVICE_KEYS => $keys]);
        $user->save();
    }

    /**
     * The env_vars keys the generated run file's app service sets in its `environment:`, as the last deploy or env var
     * apply wrote them.
     *
     * @return list<string>
     */
    public static function serviceKeys(User $user): array
    {
        return self::keysIn($user, self::SERVICE_KEYS);
    }

    /**
     * $replaced with the keys the run file's app service sets: read before the env files are rewritten, which records
     * the new set, so keys removed with `apply: none` since the last deploy or apply are replaced too.
     *
     * @param  list<string>  $replaced
     * @return list<string>
     */
    public static function keysToReplace(User $user, array $replaced): array
    {
        return array_values(array_unique([...$replaced, ...self::serviceKeys($user)]));
    }

    /**
     * The env_vars keys the last deploy or env var apply delivered to the app: merged into .env,
     * or set on its service outside it.
     *
     * @return list<string>
     */
    public static function appliedKeys(User $user): array
    {
        return array_values(array_unique([...self::mergedOverrideKeys($user), ...self::keysIn($user, self::SERVICE_KEYS)]));
    }

    private function writeEnv(string $path, string $contents, ?string $chown): void
    {
        $this->dind->system()->filesystem()->writeFileReplacingPath($path, $contents, $chown, $this->envMode($path));
    }

    /**
     * The mode a `.env` file is written with: $new for a file not there yet (owner-only by default,
     * NEW_NESTED_COPY for a nested copy), an existing file's own mode never wider than 0644.
     */
    private function envMode(string $envPath, int $new = 0600): string
    {
        $current = $this->dind->system()->filesystem()->mode($envPath);

        return sprintf('%o', $current === null ? $new : $current & 0644);
    }

    private function secretSeed(): string
    {
        return $this->dind->strategy()->secrets()->for('compose-placeholders');
    }

    private function usesComposeStrategy(): bool
    {
        $strategy = $this->dind->userModel()->getDeployStrategy();

        return $strategy === Strategies::COMPOSE || $strategy === Strategies::PAEMD;
    }

    /**
     * The project's own compose file and the run file, when they differ.
     *
     * @return array<int, string>
     */
    private function composeFilePaths(): array
    {
        return array_unique(array_filter([
            $this->dind->userAppExistingComposeFilePath(),
            $this->dind->userAppComposeFilePath(),
        ]));
    }

    /**
     * The `.env` compose interpolates the run file with, once {@see apply()}
     * has written it: a host port taken from it is the port compose publishes.
     *
     * @return array<string, string>
     */
    public function forPortDetection(): array
    {
        return EnvFile::variables($this->dind->projectTree()->readIn($this->dind->userAppDirPath(), '.env') ?? '');
    }

    /**
     * What compose may interpolate the project's files with, for the hardener to check mount sources against: it runs
     * before {@see apply()} writes `.env`, so this is every value that can end up there, the app config's `env:`,
     * the nested compose directory's `.env` and the engine's own env files compose reads ({@see Paths::envFiles()})
     * included. `PWD` is the directory compose runs in and `USER` the account it runs as, whatever `.env` says.
     *
     * @return array<string, list<?string>>
     */
    public function forInterpolation(?string $composePath = null): array
    {
        return $this->forInterpolationIn($this->dind->userAppDirPath(), $composePath);
    }

    /**
     * {@see forInterpolation()} for the compose files in $projectDir, such as a push's incoming copy.
     *
     * @return array<string, list<?string>>
     */
    public function forInterpolationIn(string $projectDir, ?string $composePath = null): array
    {
        return $this->interpolationWith($this->dind->userModel()->getEnvVars(), $projectDir, $composePath);
    }

    /**
     * @param  array<string, string>  $accountVars
     * @return array<string, list<?string>>
     */
    private function interpolationWith(array $accountVars, string $projectDir, ?string $composePath = null): array
    {
        $tree = $this->dind->projectTree();
        $example = null;
        EnvTemplates::first(static function (string $name) use ($tree, $projectDir, &$example): bool {
            $example = $tree->readIn($projectDir, $name);

            return $example !== null;
        });

        $env = ComposeInterpolation::environment(
            $tree->readIn($projectDir, '.env'),
            $example,
            $accountVars
        );
        $env = ComposeInterpolation::withValues($env, $this->appConfigValues());
        $env = ComposeInterpolation::withValues($env, $this->nestedComposeEnvValues($projectDir, $composePath));
        foreach ([EngineArtifacts::ENV_COMPOSE, EngineArtifacts::ENV_OVERRIDES] as $engineEnvFile) {
            $env = ComposeInterpolation::withFileValues($env, ComposeDotEnv::variables($tree->readIn($projectDir, $engineEnvFile) ?? ''));
        }
        $client = Privileged::accountCompose($this->dind->username())->clientEnvironment($this->dind->homeDirPath(), ['PWD' => $projectDir]);

        return ComposeInterpolation::withClientValues($env, array_intersect_key($client, array_flip(self::KNOWN_CLIENT_VARIABLES)));
    }

    /**
     * What the compose files compose would start the app from reach that the hardening keeps away, with every value
     * their variables may have now: the account can rewrite them, and its env files, between deploys.
     *
     * @return list<string>
     */
    public function refusedInComposeFiles(): array
    {
        return $this->refusedInComposeFilesIn($this->dind->userAppDirPath(), $this->dind->userAppComposeFiles());
    }

    /**
     * {@see refusedInComposeFiles()} without the account's stored env vars: what is refused whichever values are about
     * to be applied, as in a run file an earlier engine wrote.
     *
     * @return list<string>
     */
    public function refusedInComposeFilesWithoutAccountVars(): array
    {
        $projectDir = $this->dind->userAppDirPath();

        return $this->refusedWith($this->interpolationWith([], $projectDir), $projectDir, $this->dind->userAppComposeFiles());
    }

    /**
     * {@see refusedInComposeFiles()} for $files in $projectDir, such as a copy's or a push's incoming one.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public function refusedInComposeFilesIn(string $projectDir, array $files): array
    {
        return $this->refusedWith($this->forInterpolationIn($projectDir), $projectDir, $files);
    }

    /**
     * @param  array<string, list<?string>>  $env
     * @param  list<string>  $files
     * @return list<string>
     */
    private function refusedWith(array $env, string $projectDir, array $files): array
    {
        $env = $this->asComposeReadsNow($env, $projectDir);
        $model = $this->dind->userModel();
        $composerCache = PhpHostBuild::accountCacheDirFor($model->getHomeDir());
        $refused = [];
        foreach ($files as $file) {
            $raw = $this->dind->projectTree()->read($file);
            if ($raw !== null) {
                $escapes = RunFileEscapes::in(ComposeYaml::parse($raw), $env, $model->username, $projectDir, $composerCache);
                $refused = [...$refused, ...array_map(static fn (string $escape): string => basename($file).": {$escape}", $escapes)];
            }
        }

        return array_values(array_unique($refused));
    }

    /**
     * $env with what Compose does not find: once {@see EngineArtifacts::ENV_COMPOSE} is there it reads that in place of
     * `.env`. Only for a check before a start, as a deploy writes that file again after it checks.
     *
     * @param  array<string, list<?string>>  $env
     * @return array<string, list<?string>>
     */
    private function asComposeReadsNow(array $env, string $projectDir): array
    {
        $files = (new Paths($this->dind))->envFiles($projectDir);
        if (! in_array(EngineArtifacts::ENV_COMPOSE, array_map(basename(...), $files), true)) {
            return $env;
        }
        $read = array_flip(self::KNOWN_CLIENT_VARIABLES);
        foreach ($files as $file) {
            $read += ComposeDotEnv::variables($this->dind->projectTree()->read($file) ?? '');
        }

        return ComposeInterpolation::withUnsetOutside($env, $read);
    }

    /**
     * @throws \RuntimeException when {@see refusedInComposeFiles()} names anything
     */
    public function refuseEscapingComposeFiles(): void
    {
        $refused = $this->refusedInComposeFiles();
        if ($refused !== []) {
            throw new \RuntimeException(
                'Not started: the compose files reach what hosting does not allow ('.implode('; ', $refused).'). '
                .'Redeploy the project, which writes them again.'
            );
        }
    }

    /**
     * The keys {@see withNestedComposeEnv()} carries into the root `.env` from the nested compose directory's own.
     *
     * @return array<string, string>
     */
    private function nestedComposeEnvValues(string $projectDir, ?string $composePath): array
    {
        if ($composePath === null
            || ! $this->usesComposeStrategy()
            || ($dir = NestedCompose::relativeDir($composePath, $projectDir)) === null
        ) {
            return [];
        }

        return EnvFile::variables($this->dind->projectTree()->readIn($projectDir, "{$dir}/.env") ?? '');
    }

    /**
     * Secrets the compose file interpolates from `.env` that nothing supplies
     * ({@see ComposeRequiredEnv}); left out, compose refuses the project or a database exits.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string> NAME => value for the keys nothing set
     */
    private function composeRequiredValues(?string $contents, array $overrides): array
    {
        if (! $this->usesComposeStrategy()) {
            return [];
        }

        $files = $this->composeFilesRequiringEnv();
        if ($files === []) {
            return [];
        }

        return ComposeRequiredEnv::missing(
            $files,
            $overrides + EnvFile::variables($contents ?? ''),
            $this->secretSeed(),
            fn (): ?string => self::httpUrl($this->dind->publicAppUrl())
        );
    }

    /**
     * @return list<array{dir: string, yaml: string}>
     */
    private function composeFilesRequiringEnv(): array
    {
        $fs = $this->dind->system()->filesystem();
        $projectDir = rtrim($this->dind->userAppDirPath(), '/');
        $read = static function (string $relative) use ($fs, $projectDir): ?string {
            $path = $projectDir.'/'.$relative;

            return $fs->fileExists($path) ? (string) $fs->fileGetContents($path) : null;
        };

        $files = [];
        foreach ($this->composeFilePaths() as $composePath) {
            if (str_starts_with($composePath, $projectDir.'/')) {
                $files = array_merge($files, ComposeRequiredEnv::collect(substr($composePath, strlen($projectDir) + 1), $read));
            }
        }

        return $files;
    }

    private static function httpUrl(?string $url): ?string
    {
        $url = rtrim(trim((string) $url), '/');

        return preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /**
     * A compose file under docker/ reads docker/.env on its own, but the run file starts from the root and reads the
     * root .env: the nested file's keys go under the root's, the root's values winning.
     */
    private function withNestedComposeEnv(string $projectDir, ?string $composePath, ?string $chown): void
    {
        if ($composePath === null
            || ! $this->usesComposeStrategy()
            || ($dir = NestedCompose::relativeDir($composePath, $projectDir)) === null
        ) {
            return;
        }

        $fs = $this->dind->system()->filesystem();
        $nestedPath = "{$projectDir}/{$dir}/.env";
        if (! $fs->fileExists($nestedPath)) {
            return;
        }
        $rootPath = "{$projectDir}/.env";
        $root = $fs->fileExists($rootPath) ? (string) $fs->fileGetContents($rootPath) : '';
        $added = array_diff_key(
            EnvFile::variables((string) $fs->fileGetContents($nestedPath)),
            EnvFile::variables($root)
        );
        if ($added === []) {
            return;
        }

        $this->writeEnv($rootPath, EnvFile::merge($root, $added), $chown);
        $this->dind->shell()->logger()?->info(
            "Compose reads {$dir}/.env when run from {$dir}/; carried its values into .env for the run from the project root: "
            .implode(', ', array_keys($added))
        );
    }

    /**
     * The row's key when it is a variable, '' otherwise.
     *
     * @param  array<string, mixed>  $row
     */
    private static function variableKey(array $row): string
    {
        return ($row['type'] ?? '') === 'variable' ? (string) ($row['key'] ?? '') : '';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function hasBlankValue(array $row): bool
    {
        return trim(trim((string) ($row['value'] ?? '')), '"\'') === '';
    }

    /**
     * Whether git tracks `.env`; no git, or git failing to answer, reads as untracked.
     * Protected so a test can force either answer without a live DinD shell.
     */
    protected function envIsTracked(): bool
    {
        $git = new GitRepository($this->dind);
        if (! $git->hasRepository()) {
            return false;
        }

        try {
            return $git->trackedAmong(['.env']) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Attach `.env.panelalpha` to the run file's services that load `.env`, or detach it from all of them. Rewrites
     * the run file only when that changes it.
     *
     * @return list<string> the services it is attached to
     */
    private function syncRunFileEnvOverrides(bool $attach): array
    {
        $fs = $this->dind->system()->filesystem();
        $runPath = $this->dind->userAppComposeFilePath();
        $raw = $this->runFileContents();
        $compose = $raw === null ? null : ComposeYaml::parse($raw);
        if ($compose === null) {
            return [];
        }

        [$updated, $services] = self::withEnvOverridesAttached($compose, $attach);

        if ($updated !== $compose) {
            $fs->writeFileReplacingPath(
                $runPath,
                ComposeYaml::dump($updated, $raw, 6, 2),
                $this->dind->userModel()->getChownString(),
                EngineArtifacts::RUN_COMPOSE_MODE
            );
        }

        return $services;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function runFile(): ?array
    {
        $raw = $this->runFileContents();

        return $raw === null ? null : ComposeYaml::parse($raw);
    }

    private function runFileContents(): ?string
    {
        $fs = $this->dind->system()->filesystem();
        $runPath = $this->dind->userAppComposeFilePath();
        if (! $fs->fileExists($runPath)) {
            return null;
        }
        $fs->assertNotSymlink($runPath);

        return (string) $fs->fileGetContents($runPath);
    }

    /**
     * @param  array<string, mixed>  $compose
     * @return array{0: array<string, mixed>, 1: list<string>} the run file, the services it is attached to
     */
    private static function withEnvOverridesAttached(array $compose, bool $attach): array
    {
        if ($attach) {
            [$updated, $services] = ComposeEnvFiles::attach($compose, EngineArtifacts::ENV_OVERRIDES);
        } else {
            [$updated] = ComposeEnvFiles::detach($compose, EngineArtifacts::ENV_OVERRIDES);
            $services = [];
        }

        return [$updated, $services];
    }

    /**
     * Comment out the template keys the compose file defaults with `${VAR:-default}`: through `env_file:` even a
     * template's value beats that default. Read from the project's compose file, or the run file once one exists.
     */
    private function withoutComposeDefaultedKeys(string $contents): string
    {
        if (! $this->usesComposeStrategy()) {
            return $contents;
        }

        $fs = $this->dind->system()->filesystem();
        $composeFile = $this->dind->userAppExistingComposeFilePath() ?? $this->dind->userAppComposeFilePath();
        if (! $fs->fileExists($composeFile)) {
            return $contents;
        }

        [$trimmed, $dropped] = self::deferToComposeDefaults(
            $contents,
            (string) $fs->fileGetContents($composeFile)
        );

        if ($dropped !== []) {
            $this->dind->shell()->logger()?->info(
                'Left to '.basename($composeFile).', which defaults them: '.implode(', ', $dropped)
            );
        }

        return $trimmed;
    }

    /**
     * The env file without the keys the compose file defaults (`${VAR:-default}`) to something else, commented out;
     * a bare `${VAR}` keeps the template's value, and so does one equal to every default: deferring it changes no
     * interpolation, and takes it from a service that reads `.env` whole (ClickHouse's password, which its own
     * health check interpolates as `${CLICKHOUSE_PASSWORD:-clickhouse}`).
     *
     * @return array{0: string, 1: list<string>} contents, the keys deferred
     */
    public static function deferToComposeDefaults(string $envContents, string $composeRaw): array
    {
        $defaults = self::composeDefaults($composeRaw);
        if ($defaults === []) {
            return [$envContents, []];
        }

        $dropped = [];
        $rows = [];
        foreach (EnvFile::parse($envContents) as $row) {
            $key = self::variableKey($row);
            if ($key !== '' && isset($defaults[$key]) && ! self::equalsEveryDefault($row, $defaults[$key])) {
                $dropped[] = $key;
                $rows[] = [
                    'type' => 'comment',
                    'text' => '# '.$key.'= # left to the compose file, which supplies a default',
                ];

                continue;
            }
            $rows[] = $row;
        }

        return $dropped === [] ? [$envContents, []] : [EnvFile::serialise($rows, EnvFile::lineEnding($envContents)), $dropped];
    }

    /**
     * Each variable the compose file defaults, with every default it is given.
     *
     * @return array<string, list<string>>
     */
    private static function composeDefaults(string $composeRaw): array
    {
        preg_match_all('/\$\{([A-Za-z_][A-Za-z0-9_]*):-([^}]*)\}?/', $composeRaw, $matches, PREG_SET_ORDER);
        $defaults = [];
        foreach ($matches as $match) {
            $defaults[$match[1]][] = $match[2];
        }

        return $defaults;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $defaults
     */
    private static function equalsEveryDefault(array $row, array $defaults): bool
    {
        $value = trim(trim((string) ($row['value'] ?? '')), '"\'');

        return array_values(array_unique($defaults)) === [$value];
    }

    /**
     * A template's APP_KEY, whatever it says, replaced: a key published in a repository is everybody's, and an
     * injected blank beats the image's. Seeded so it is stable across redeploys; a null seed gives a random key.
     */
    private static function withGeneratedSecrets(string $contents, ?string $seed = null): string
    {
        foreach (EnvFile::parse($contents) as $row) {
            if (self::variableKey($row) === 'APP_KEY') {
                return EnvFile::merge($contents, [
                    'APP_KEY' => $seed === null
                        ? 'base64:'.base64_encode(random_bytes(32))
                        : ComposePlaceholders::publishedSecret('APP_KEY', $seed),
                ]);
            }
        }

        return $contents;
    }

    /**
     * An APP_KEY line for a Laravel .env that has none, or only a blank one.
     * Same seeded value as {@see withGeneratedSecrets()}, so stable across redeploys.
     *
     * @return array{0: string, 1: bool} contents, whether the key was set
     */
    public static function withAppKeyLine(?string $contents, string $seed): array
    {
        foreach (EnvFile::parse($contents ?? '') as $row) {
            if (self::variableKey($row) === 'APP_KEY' && ! self::hasBlankValue($row)) {
                return [(string) $contents, false];
            }
        }

        return [EnvFile::merge($contents ?? '', ['APP_KEY' => ComposePlaceholders::publishedSecret('APP_KEY', $seed)]), true];
    }

    /**
     * Signing keys and tokens a `.env.example` sets to a well-known placeholder (SECRET_KEY=changeme), with the compose path's
     * seed and rule. APP_KEY is left to withGeneratedSecrets; keys the account set are left to its env_vars.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: string, 1: list<string>} contents, the keys replaced
     */
    public static function withoutPublishedSecrets(string $contents, string $seed, array $overrides = []): array
    {
        $generated = [];
        foreach (EnvFile::parse($contents) as $row) {
            $key = self::variableKey($row);
            if ($key === '' || $key === 'APP_KEY' || isset($overrides[$key])
                || ! self::isPublishedPlaceholder($key, (string) ($row['value'] ?? ''))
            ) {
                continue;
            }
            $generated[$key] = ComposePlaceholders::publishedSecret($key, $seed, (string) ($row['value'] ?? ''));
        }

        return $generated === []
            ? [$contents, []]
            : [EnvFile::merge($contents, $generated), array_keys($generated)];
    }

    private static function isPublishedPlaceholder(string $key, string $value): bool
    {
        return ComposePlaceholders::isPublishedSecret($key, $value) || ComposePlaceholders::isPublishedToken($key, $value);
    }

    /**
     * The app's own signing keys a template leaves empty ({@see ComposePlaceholders::isBlankOwnSecret()}), given a
     * seeded secret in the shape the comment above asks for (`openssl rand -hex 32`, `-base64 32`). Keys the account
     * set are left to its env_vars.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: string, 1: list<string>} contents, the keys filled
     */
    public static function withBlankOwnSecretsFilled(string $contents, string $seed, array $overrides = []): array
    {
        $filled = [];
        $comment = '';
        foreach (EnvFile::parse($contents) as $row) {
            $key = self::variableKey($row);
            if ($key !== '' && ! isset($overrides[$key])
                && ComposePlaceholders::isBlankOwnSecret($key, (string) ($row['value'] ?? ''))
            ) {
                $filled[$key] = ComposePlaceholders::requiredSecretValue(
                    $key,
                    $seed,
                    ComposePlaceholders::hintedLength($comment),
                    ComposePlaceholders::hintedBase64Bytes($comment)
                );
            }
            $comment = ($row['type'] ?? '') === 'comment' ? $comment.' '.(string) ($row['text'] ?? '') : '';
        }

        return $filled === []
            ? [$contents, []]
            : [EnvFile::merge($contents, $filled), array_keys($filled)];
    }

    /**
     * A template's fill-in-the-blank values, commented out: through `env_file:` they would
     * beat the image's own `ENV` default. So is an empty process variable ({@see PROCESS_VARIABLES}),
     * which would empty the image's `PATH` or `HOME`. Keys the account set are a person's answer and kept.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: string, 1: list<string>} contents, the keys left out
     */
    public static function withoutTemplatePlaceholders(string $contents, array $overrides = []): array
    {
        $blanks = [];
        $rows = [];
        foreach (EnvFile::parse($contents) as $row) {
            $key = self::variableKey($row);
            if ($key !== '' && ! isset($overrides[$key]) && self::isTemplateBlank($key, (string) ($row['value'] ?? ''))) {
                $blanks[] = $key;
                $rows[] = [
                    'type' => 'comment',
                    'text' => '# '.$key.'='.(string) ($row['value'] ?? '')
                        .' # a blank in .env.example, left to the image',
                ];

                continue;
            }
            $rows[] = $row;
        }

        return $blanks === [] ? [$contents, []] : [EnvFile::serialise($rows, EnvFile::lineEnding($contents)), $blanks];
    }

    private static function isTemplateBlank(string $key, string $value): bool
    {
        return ComposePlaceholders::isTemplatePlaceholder($value)
            || (in_array($key, self::PROCESS_VARIABLES, true) && trim(trim($value), '"\'') === '');
    }

    /**
     * An example is copied into a file Compose parses strictly; a line meant
     * for a shell (`unset A B`) would stop the stack, so it is commented out.
     */
    private static function withoutComposeRejectedLines(string $contents, string $name, ?DeployLogger $logger): string
    {
        [$contents, $lines] = EnvFile::withoutComposeRejectedLines($contents);
        self::logComposeRejectedLines($name, $lines, '', $logger);

        return $contents;
    }

    /** @param list<int> $lines */
    private static function logComposeRejectedLines(string $name, array $lines, string $where, ?DeployLogger $logger): void
    {
        if ($lines !== []) {
            $logger?->info(
                "Commented out {$name} line(s) ".implode(', ', $lines).$where
                .': they are not KEY=VALUE, and Docker Compose refuses to read an env file that has them'
            );
        }
    }

    /**
     * A public-URL key `.env.example` leaves blank, set to the account's address: set-but-empty
     * is worse than unset. Only the keys that always mean the site's own URL are filled.
     *
     * @param  array<string, string>  $overrides
     * @return array{0: string, 1: list<string>} contents, the keys filled
     */
    public static function withPublicUrlBlanksFilled(string $contents, ?string $publicUrl, array $overrides = []): array
    {
        $url = is_string($publicUrl) ? trim($publicUrl) : '';
        if (preg_match('#^https?://#i', $url) !== 1) {
            return [$contents, []];
        }

        $filled = [];
        $rows = [];
        foreach (EnvFile::parse($contents) as $row) {
            if (self::isBlankPublicUrlRow($row, $overrides)) {
                $row['value'] = $url;
                $filled[] = (string) $row['key'];
            }
            $rows[] = $row;
        }

        return $filled === [] ? [$contents, []] : [EnvFile::serialise($rows, EnvFile::lineEnding($contents)), $filled];
    }

    /**
     * @param  array<string, string>  $overrides
     * @return list<string>
     */
    public static function blankPublicUrlKeys(string $contents, array $overrides = []): array
    {
        $keys = [];
        foreach (EnvFile::parse($contents) as $row) {
            if (self::isBlankPublicUrlRow($row, $overrides)) {
                $keys[] = (string) $row['key'];
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, string>  $overrides
     */
    private static function isBlankPublicUrlRow(array $row, array $overrides): bool
    {
        $key = self::variableKey($row);

        return $key !== ''
            && in_array($key, PublicUrlEnvironment::blankFillKeys(), true)
            && ! isset($overrides[$key])
            && self::hasBlankValue($row);
    }

    /** {@see materializeComposeEnvFiles()} for the compose file as it is now, which a host build may have rewritten. */
    public function createMissingComposeEnvFiles(): void
    {
        $this->materializeComposeEnvFiles($this->dind->userAppDirPath(), $this->dind->userModel()->getChownString());
    }

    /**
     * The nested `.env` copies alone, for a build that runs before {@see apply()}: a PHP project's frontend is
     * compiled while its strategy is applied, and a Vite or Next.js package in it reads its own `.env`. The root
     * `.env` is left to apply(), which would take one already there for the checkout's own. apply() skips the
     * copies made here, so each is written once.
     */
    public function materializeNestedEnvExamplesForBuild(string $projectDir, ?string $chown): void
    {
        $logger = $this->dind->shell()->logger();
        foreach (EnvFile::nestedEnvExampleCopies($projectDir) as $copy) {
            if (str_contains($copy['relative'], '/')) {
                $this->materializeNestedEnvExample($copy, $projectDir, $chown, $logger);
            }
        }
    }

    private function materializeNestedEnvExamples(string $projectDir, ?string $chown): void
    {
        $logger = $this->dind->shell()->logger();
        foreach (EnvFile::nestedEnvExampleCopies($projectDir) as $copy) {
            $this->materializeNestedEnvExample($copy, $projectDir, $chown, $logger);
        }
        $this->materializeComposeEnvFiles($projectDir, $chown);
    }

    /**
     * One nested `.env` from its example: a template's secrets are replaced as at the root, a
     * real `.env` used as the source is copied as it is. A new copy gets NEW_NESTED_COPY.
     *
     * @param  array{example: string, dest: string, relative: string}  $copy
     */
    private function materializeNestedEnvExample(array $copy, string $projectDir, ?string $chown, ?DeployLogger $logger): void
    {
        $system = $this->dind->system();
        $fs = $system->filesystem();
        if (is_dir($copy['dest'])) {
            $system->exec(Privileged::files()->removeTree($copy['dest']));
        }
        $contents = $copy['example'] === ''
            ? ''
            : (EnvFile::asUtf8((string) $fs->fileGetContents($copy['example'])) ?? '');
        $replaced = [];
        $filled = [];
        if ($contents !== '' && self::isTemplateFile($copy['example'])) {
            [$contents, $replaced, $shaped] = $this->withTemplateSecretsReplaced($contents);
            self::logShapedSecrets($shaped, $copy['relative'], $logger);
            // A blank the app signs with itself (Ignidash's BETTER_AUTH_SECRET) is set at the root the
            // same way: an empty one reaches the container from env_file and fails its first service.
            [$contents, $filled] = self::withBlankOwnSecretsFilled($contents, $this->secretSeed());
        }
        if ($contents !== '') {
            $contents = self::withoutComposeRejectedLines(
                $contents,
                ltrim(substr($copy['example'], strlen($projectDir)), '/'),
                $logger
            );
        }
        $fs->writeFileReplacingPath($copy['dest'], $contents, $chown, $this->envMode($copy['dest'], self::NEW_NESTED_COPY));
        self::logNestedCopy($copy, $replaced, $filled, $logger);
    }

    /**
     * @param  array{example: string, dest: string, relative: string}  $copy
     * @param  list<string>  $replaced
     * @param  list<string>  $filled
     */
    private static function logNestedCopy(array $copy, array $replaced, array $filled, ?DeployLogger $logger): void
    {
        $logger?->info(
            $copy['example'] === ''
                ? 'Created empty '.$copy['relative'].' (required by compose env_file)'
                : 'Created '.$copy['relative'].' from '.basename($copy['example'])
        );
        foreach ($replaced as $key) {
            $logger?->info("Replaced the published placeholder in {$key} of {$copy['relative']} with a generated secret");
        }
        if ($filled !== []) {
            $logger?->info("Generated the app's own signing secrets {$copy['relative']} leaves empty: ".implode(', ', $filled));
        }
    }

    private static function isTemplateFile(string $path): bool
    {
        return preg_match('/\.(?:example|sample|template|dist)$/', $path) === 1 || EnvTemplates::isTemplate($path);
    }

    /**
     * Create, empty, every `env_file:` the project's or the run compose file names that is
     * missing: Compose V2 refuses to start without it, even when every value has a default.
     */
    private function materializeComposeEnvFiles(string $projectDir, ?string $chown): void
    {
        $fs = $this->dind->system()->filesystem();
        $logger = $this->dind->shell()->logger();
        foreach ($this->composeFilePaths() as $composePath) {
            if (! $fs->fileExists($composePath)) {
                continue;
            }
            $raw = $fs->fileGetContents($composePath);
            foreach (EnvFile::composeEnvFileRelativePathsFromYaml($raw) as $relative) {
                $dest = $projectDir.'/'.$relative;
                if ($fs->fileExists($dest)) {
                    continue;
                }
                $fs->writeFileReplacingPath($dest, '', $chown, $this->emptyEnvFileMode($relative, $dest));
                $logger?->info("Created empty {$relative} (required by compose env_file)");
            }
        }
    }

    /** A root `.env` is owner-only like every root `.env` the engine creates; a nested one is NEW_NESTED_COPY. */
    private function emptyEnvFileMode(string $relative, string $dest): string
    {
        return $relative === '.env' ? $this->envMode($dest) : $this->envMode($dest, self::NEW_NESTED_COPY);
    }

    /**
     * @return list<string>
     */
    private static function mergedOverrideKeys(User $user): array
    {
        return self::keysIn($user, self::MERGED_OVERRIDES);
    }

    /**
     * @return list<string>
     */
    private static function keysIn(User $user, string $detail): array
    {
        $keys = $user->getDetails()[$detail] ?? [];

        return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
    }

    /**
     * $keys back to their value in the base .env (.env.default, written
     * before the overrides were merged), or out of .env when the base has none.
     *
     * @param  list<string>  $keys
     * @return array{0: string, 1: list<string>} contents, the keys changed
     */
    public static function withoutMergedOverrides(string $contents, string $base, array $keys): array
    {
        if ($keys === []) {
            return [$contents, []];
        }
        $baseRows = [];
        foreach (EnvFile::parse($base) as $row) {
            if (($row['type'] ?? '') === 'variable') {
                $baseRows[(string) $row['key']] = $row;
            }
        }
        $rows = [];
        $changed = [];
        foreach (EnvFile::parse($contents) as $row) {
            $key = ($row['type'] ?? '') === 'variable' ? (string) $row['key'] : null;
            if ($key === null || ! in_array($key, $keys, true)) {
                $rows[] = $row;

                continue;
            }
            $changed[$key] = true;
            if (isset($baseRows[$key])) {
                $rows[] = $baseRows[$key];
            }
        }

        return $changed === [] ? [$contents, []] : [EnvFile::serialise($rows, EnvFile::lineEnding($contents)), array_keys($changed)];
    }
}
