<?php

namespace Tests\Unit\Deploy\Dind;

use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Platform\Runtime\Php\PhpHostBuild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRoot;

/**
 * The host builds of host-build-cases.json, whose scripts the broker's tests pin word for word: the builder still
 * asks for each with the action, working directory, image and values recorded there.
 */
class HostBuildCasesTest extends TestCase
{
    private const FILE = '/dockerfiles/root-broker/tests/host-build-cases.json';

    private const PHP_IMAGE = 'panelalpha/php:8.3-cli-bookworm-pa1234abcd';

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 5).self::FILE), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param  array{caller: array<string, list<mixed>>, action: string, workdir: string, image: string, values: list<string>}  $case */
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
     * @param  array<string, list<mixed>>  $caller
     * @return list<string>
     */
    private function request(array $caller): array
    {
        $builder = new DindHostBuilder('3072m', '/etc/ssl/certs/ca-certificates.crt', 'panelalpha-build');
        $account = new EngineAccount('alice', '/home/alice', '1001:1002');
        $kind = (string) array_key_first($caller);
        $given = $caller[$kind];

        return match ($kind) {
            'node' => $builder->nodeBuildArgv($account, ...$given),
            'site' => $builder->siteBuildArgv($account, ...$given),
            'php' => $this->phpBuild($builder, $account, ...$given),
            'composer' => $builder->composerInstallArgv($account, ...$given),
            'rust' => $builder->rustLibrariesArgv($account, ...$given),
            default => throw new \UnexpectedValueException("no host build {$kind}"),
        };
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
