<?php

namespace App\Lib\Deploy\Inspect\Report;

use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Detect\DeployabilityCheck;
use App\Lib\Deploy\Detect\DeployRefusal;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\LibraryDocsSite;
use App\Lib\Deploy\Platform\ManifestException;
use App\Lib\Deploy\Platform\PlatformCandidates;
use App\Lib\Deploy\Platform\PlatformStage;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use App\Lib\Deploy\Platform\Runtime\Requirement;
use App\Lib\Deploy\Platform\Serve\ServeResolver;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Findings\Finding;
use InvalidArgumentException;

/**
 * What the engine would do with this directory: the platform it matched, the toolchain that implies, the commands it
 * would run, and whether it could deploy the project at all.
 */
final class ApplicationReport
{
    public const DEPLOY_REFUSED = 'deploy_refused';

    public const PYTHON_ENTRY_POINT_MISSING = 'python_entry_point_missing';

    private readonly string $projectDir;

    private ?Finding $issue;

    /**
     * @param  array<string, mixed>  $decision
     * @param  ?Finding  $issue  a reason detection itself already rejected the
     *                           project, which outranks anything found here
     */
    public function __construct(
        string $projectDir,
        private readonly ProjectContext $context,
        private readonly array $decision,
        private readonly ?string $appConfigOrigin,
        private readonly ?AppConfig $appConfig,
        ?Finding $issue = null,
        private readonly ?DeployPlan $plan = null,
        private readonly ?string $recipe = null
    ) {
        $this->projectDir = rtrim($projectDir, '/');
        $this->issue = $issue;
    }

    /**
     * The decision for a project whose deployment could not be worked out.
     *
     * @return array<string, mixed>
     */
    public static function undeployable(): array
    {
        return [
            'strategy' => Strategies::FALLBACK,
            'label' => 'Unknown',
            'compose_path' => null,
            'dockerfile' => null,
            'port_hint' => null,
            'runtime' => null,
        ];
    }

    /**
     * `build_args` picks a Dockerfile's variant, `database` is for an app that blocks without one, `candidates` are the
     * recipes that could deploy it, best first, and `app_root` the subtree deployed as the app. `deployable` follows
     * `verdict`, so a placeholder-only deploy is not.
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $this->issue ??= $this->deployabilityIssue();
        $verdict = DeployVerdict::of($this->decision, $this->context, $this->issue);
        $composePath = $this->decision['compose_path'] ?? null;

        return [
            'strategy' => (string) $this->decision['strategy'],
            'platform' => $this->declared('platform'),
            'label' => (string) $this->decision['label'],
            'runtime' => $this->decision['runtime'] ?? null,
            'serving' => $this->serving(),
            'image' => $this->declared('image'),
            'package_manager' => $this->packageManager(),
            'output_directory' => $this->decision['output_directory'] ?? null,
            'app_root' => AppRoot::relative($this->decision) ?: null,
            'dockerfile' => $this->decision['dockerfile'] ?? null,
            'build_args' => $this->buildArgs(),
            'database' => $this->declared('database'),
            'compose_file' => is_string($composePath) ? $this->relative($composePath) : null,
            'static_index' => $this->decision['static_index'] ?? null,
            'app_config' => $this->appConfigOrigin,
            'candidates' => $this->candidates(),
            'docs_sites' => $this->docsSites(),
            'verdict' => $verdict->verdict,
            'deployable' => $verdict->deployable(),
            'issue' => $verdict->issue?->toArray(),
            'toolchain' => $this->toolchain(),
            'commands' => $this->commands(),
            'stages' => $this->stages(),
        ];
    }

    /**
     * `predicted` when `runtime` and `output_directory` are detection's guess for a build made on the host, which is served
     * as what that build writes decides ({@see ServeResolver}); `declared` when the recipe fixes them.
     */
    private function serving(): string
    {
        $strategy = (string) $this->decision['strategy'];
        $runtime = is_string($this->decision['runtime'] ?? null) ? $this->decision['runtime'] : null;

        return $strategy !== Strategies::STATIC && DeployCompose::servedFromHostBuild($strategy, $runtime) ? 'predicted' : 'declared';
    }

    /**
     * @return array{install: ?string, build: ?string, start: ?string}
     */
    private function commands(): array
    {
        return [
            'install' => self::commandOrNull($this->decision['install_command'] ?? null),
            'build' => self::commandOrNull($this->decision['build_command'] ?? null),
            'start' => self::commandOrNull($this->decision['start_command'] ?? null),
        ];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function stages(): array
    {
        return StageSchedule::of(
            $this->context,
            $this->decision,
            $this->appConfig,
            $this->plan,
            $this->recipe
        );
    }

    /**
     * Every recipe that could deploy this project, best first. A broken manifest is an empty list rather than a 500:
     * detection has already run, so whatever the report says about the deploy is still true.
     *
     * @return list<array<string, mixed>>
     */
    private function candidates(): array
    {
        try {
            return PlatformCandidates::forContext($this->context);
        } catch (ManifestException) {
            return [];
        }
    }

    /**
     * A library repository's documentation sites, the one deployed being the `app_root`; several are listed and none chosen.
     *
     * @return list<array<string, string>>
     */
    private function docsSites(): array
    {
        $sites = $this->decision[LibraryDocsSite::SITES] ?? null;

        return is_array($sites) ? array_values(array_filter($sites, 'is_array')) : [];
    }

    /**
     * A start command serving the "did not start" page means the runtime found nothing to run, so it is not deployable:
     * otherwise the refusal sits in the command text and `true` in the field callers branch on.
     */
    private function deployabilityIssue(): ?Finding
    {
        try {
            DeployabilityCheck::assert($this->decision, $this->projectDir);
        } catch (InvalidArgumentException $e) {
            if (! $this->preparedByTheAppConfig($e)) {
                return DeployRefusal::findingOf($e, self::DEPLOY_REFUSED);
            }
        }

        $start = $this->decision['start_command'] ?? null;
        if (is_string($start) && str_contains($start, PythonRuntime::PLACEHOLDER_DIR)) {
            return new Finding(self::PYTHON_ENTRY_POINT_MISSING, 'No start command could be worked out. A wsgi.py or asgi.py '
                .'needs a server to run it -- declare gunicorn or uvicorn. Otherwise name the entry point in a '
                .'panelalpha.yaml, declare one [project.scripts] entry, or add app.py, main.py '
                .'or server.py (or a single script with an `if __name__ == "__main__":` guard).');
        }

        return null;
    }

    /**
     * The deploy runs the app config's prepare commands before it checks the checkout, and they may write the file the
     * check asks for (Galette's prepare moves composer.json into its app_root); inspect does not run them.
     */
    private function preparedByTheAppConfig(InvalidArgumentException $refusal): bool
    {
        return $refusal instanceof DeployRefusal
            && $refusal->refusal === DeployabilityCheck::ROOT_FILE_MISSING
            && $this->appConfig !== null
            && (($this->appConfig->setupCommands() ?? '') !== '' || $this->appConfig->commands(PlatformStage::PREPARE) !== []);
    }

    /**
     * The toolchain the project needs, at the versions its own files ask for, each with the `source` that makes it
     * checkable: "php 8.3 (from composer.json require.php)" rather than "php 8.3".
     *
     * @return list<array<string, string>>
     */
    private function toolchain(): array
    {
        $requirements = $this->decision['requirements'] ?? null;
        if (! is_array($requirements)) {
            return [];
        }

        $described = [];
        foreach ($requirements as $requirement) {
            if ($requirement instanceof Requirement) {
                $described[] = [
                    'id' => $requirement->id,
                    'version' => $requirement->version,
                    'constraint' => $requirement->constraint,
                    'source' => $requirement->source,
                    'role' => $requirement->role,
                ];
            }
        }

        return $described;
    }

    /**
     * The Dockerfile ARG values this deploy would pass, as a map; empty rather than absent when the platform sets none,
     * so a caller need not tell "no args" from "field missing".
     *
     * @return array<string, string>
     */
    private function buildArgs(): array
    {
        $declared = $this->decision['build_args'] ?? null;
        if (! is_array($declared)) {
            return [];
        }

        $args = [];
        foreach ($declared as $name => $value) {
            if (is_string($name) && $name !== '' && (is_string($value) || is_int($value))) {
                $args[$name] = (string) $value;
            }
        }

        return $args;
    }

    private function packageManager(): ?string
    {
        $declared = $this->declared('package_manager');
        if ($declared !== null && $declared !== '') {
            return $declared;
        }
        if (! $this->context->hasFile('package.json')) {
            return null;
        }

        return JsPackageManager::detectPackageManager($this->context->files, $this->context->package() ?? []);
    }

    /** A field the decision set, as a string, or null when it said nothing. */
    private function declared(string $key): ?string
    {
        return isset($this->decision[$key]) ? (string) $this->decision[$key] : null;
    }

    private function relative(string $path): string
    {
        $prefix = $this->projectDir.'/';

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
    }

    private static function commandOrNull(mixed $command): ?string
    {
        return is_string($command) && trim($command) !== '' ? $command : null;
    }
}
