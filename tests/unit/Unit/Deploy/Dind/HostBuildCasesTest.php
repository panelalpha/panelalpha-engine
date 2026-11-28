<?php

namespace Tests\Unit\Deploy\Dind;

use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\Lib\Deploy\Platform\Runtime\HostBuildCommands;
use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use App\Lib\Deploy\Platform\Runtime\RustRuntime;
use App\Lib\Deploy\Platform\Runtime\StaleLockfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRoot;

/**
 * The host builds of host-build-cases.json, whose scripts the broker's tests pin word for word: from the install and
 * build the engine wrote, the builder asks for each with the action, working directory, image and values recorded there.
 */
class HostBuildCasesTest extends TestCase
{
    private const FILE = '/dockerfiles/root-broker/tests/host-build-cases.json';

    private const PHP_IMAGE = 'panelalpha/php:8.3-cli-bookworm-pa1234abcd';

    private const MAVEN_PACKAGE = 'mvn -B -DskipTests -Dspotless.apply.skip=true -Dspotless.check.skip=true package';

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 5).self::FILE), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            yield $case['name'] => [$case];
        }
    }

    private string $fixture = '';

    protected function tearDown(): void
    {
        if ($this->fixture !== '') {
            exec('rm -rf '.escapeshellarg($this->fixture));
        }
    }

    /** @param  array{caller: array<string, mixed>, action: string, workdir: string, image: string, values: list<string>}  $case */
    #[DataProvider('cases')]
    public function test_the_builder_asks_for_the_recorded_build(array $case): void
    {
        $request = $this->request($case['caller']);
        $build = LocalRoot::build($request);

        $this->assertSame(
            [$case['action'], $case['workdir'], $case['image'], $case['values']],
            [LocalRoot::action($request), $build['workdir'], $build['image'], $build['steps']]
        );
    }

    /**
     * @param  array<string, mixed>  $caller
     * @return list<string>
     */
    private function request(array $caller): array
    {
        $builder = new DindHostBuilder('3072m', '/etc/ssl/certs/ca-certificates.crt', 'panelalpha-build');
        $account = new EngineAccount('alice', '/home/alice', '1001:1002');
        $kind = (string) array_key_first($caller);
        $given = $caller[$kind];

        return match ($kind) {
            'node' => $this->nodeBuild($builder, $account, $caller, ...$given),
            'go' => $this->goBuild($builder, $account, ...$given),
            'runtime' => $this->runtimeBuild($builder, $account, ...$given),
            'site' => $builder->siteBuildArgv($account, $given[0], HostBuildCommands::of($given[1], $given[2]), ...array_slice($given, 3)),
            'php' => $this->phpBuild($builder, $account, ...$given),
            'composer' => $builder->composerInstallArgv($account, ...$given),
            'rust' => $builder->rustLibrariesArgv($account, ...$given),
            default => throw new \UnexpectedValueException("no host build {$kind}"),
        };
    }

    /**
     * As HostCompile asks: an unfrozen retry keeps the lockfiles, a webpack 4 build turns on legacy OpenSSL.
     *
     * @param  array<string, mixed>  $caller
     * @param  array<string, string|int>  $env
     * @return list<string>
     */
    private function nodeBuild(
        DindHostBuilder $builder,
        EngineAccount $account,
        array $caller,
        string $image,
        string $install,
        string $build,
        array $env,
        bool $isolateNodeModules,
        bool $isNode,
        string $appRoot
    ): array {
        $unfrozen = ($caller['retry'] ?? null) === 'unfrozen';
        $commands = $unfrozen
            ? HostBuildCommands::of((string) StaleLockfile::unfrozen($install), $build, StaleLockfile::keptSteps($install))
            : HostBuildCommands::of($install, $build);
        $commands = ($caller['legacy'] ?? false) === true ? $commands->withLegacyOpenssl() : $commands;

        return $builder->nodeBuildArgv($account, $image, $commands, $env, $isolateNodeModules, $isNode, $appRoot);
    }

    /**
     * A Go project's own files, built with the engine's go.build line, optional or followed by a command of the app
     * config's.
     *
     * @param  array<string, string>  $files
     * @return list<string>
     */
    private function goBuild(
        DindHostBuilder $builder,
        EngineAccount $account,
        string $image,
        array $files,
        string $source,
        string $install,
        string $after,
        bool $optional,
        string $appRoot
    ): array {
        $dir = $this->project($files);
        $url = $source === '' ? null : $source;
        $go = GoRuntime::buildCommand($dir, $url);
        $build = ($optional ? '{ { '.$go.'; } || true; }' : $go).$after;

        return $builder->nodeBuildArgv($account, $image, HostBuildCommands::of($install, $build, GoRuntime::buildSteps($dir, $url)), [], true, false, $appRoot);
    }

    /**
     * A Python, Rust or Java project's own files, built with the install and build its manifest resolves there.
     *
     * @param  array<string, string>  $files
     * @return list<string>
     */
    private function runtimeBuild(DindHostBuilder $builder, EngineAccount $account, string $image, string $runtime, array $files, string $appRoot): array
    {
        $dir = $this->project($files);
        $context = ProjectContext::at($dir);
        [$install, $build, $steps] = match ($runtime) {
            'python' => [PythonRuntime::installCommand($context->files, $context->contents('pyproject.toml')), '', PythonRuntime::installSteps($context->files, $context->contents('pyproject.toml'))],
            'rust' => [RustRuntime::systemPackages(), RustRuntime::buildCommand($dir), RustRuntime::buildSteps($dir)],
            'maven' => ['', self::MAVEN_PACKAGE.' && '.JavaRuntime::artifactCheckCommand(), JavaRuntime::buildSteps($dir)],
            'gradle' => ['', JavaRuntime::gradleBuildCommand($dir).' && '.JavaRuntime::artifactCheckCommand(), JavaRuntime::buildSteps($dir)],
            default => throw new \UnexpectedValueException("no runtime {$runtime}"),
        };

        return $builder->nodeBuildArgv($account, $image, HostBuildCommands::of($install, $build, $steps), [], false, false, $appRoot);
    }

    /** @param  array<string, string>  $files */
    private function project(array $files): string
    {
        $this->fixture = sys_get_temp_dir().'/host-build-case-'.bin2hex(random_bytes(6));
        foreach ($files as $path => $content) {
            @mkdir(dirname($this->fixture.'/'.$path), 0777, true);
            file_put_contents($this->fixture.'/'.$path, $content);
        }

        return $this->fixture;
    }

    /** @return list<string> */
    private function phpBuild(
        DindHostBuilder $builder,
        EngineAccount $account,
        string $install,
        string $build,
        bool $hasComposer,
        ?string $minor,
        bool $contradicted,
        ?string $manifest,
        bool $mirror,
        ?string $composerJson,
        string $appRoot,
        bool $withCache
    ): array {
        $steps = PhpHostBuild::steps($install, $build, $hasComposer, $minor, $contradicted, $manifest !== null, $manifest !== null && $mirror, $composerJson);

        return $builder->phpBuildArgv($account, self::PHP_IMAGE, $steps, $appRoot, $withCache, $manifest);
    }
}
