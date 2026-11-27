<?php

namespace Tests\Integration\Deploy\CacheManager;

use App\Lib\Deploy\CacheManager\BuildCache;
use App\Lib\Deploy\CacheManager\BuildCacheBuilder;
use App\System\Privileged;
use PHPUnit\Framework\TestCase;
use Tests\Support\BuildCacheFixtures;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;

class BuildCacheTest extends TestCase
{
    use BuildCacheFixtures;

    private const DIGEST = 'sha256:abcabcabcabcabcabcabcabcabcabcabcabcabcabcabcabcabcabcabcabcabca';

    public function test_the_build_is_named_by_its_values_alone(): void
    {
        $request = (new BuildCacheBuilder('panelalpha-build'))->buildArgv(
            self::WORK.'/src',
            self::WORK.'/out-0000000f',
            ['context' => '', 'dockerfile' => 'docker/Dockerfile', 'target' => null, 'args' => ['VERSION' => '1']]
        );

        $this->assertSame('build-cache.buildDockerfile', LocalRoot::action($request));
        $this->assertSame([
            'network' => 'panelalpha-build', 'memory' => '4g', 'pids' => '4096', 'source' => self::WORK.'/src',
            'out' => self::WORK.'/out-0000000f', 'context' => '', 'dockerfile' => 'docker/Dockerfile', 'target' => '',
            'args' => ['VERSION' => '1'], 'layouts' => [],
        ], LocalRoot::buildDockerfile($request));
        $this->assertSame([], LocalRoot::plain($request));
    }

    public function test_publishing_copies_the_layout_to_the_writer_and_runs_no_repository_code(): void
    {
        $request = Privileged::scripts()->publishBuildCache(self::WORK.'/out-0000000f', BuildCache::hostRef('buildcache/github.com/acme/app:main'));

        $this->assertSame('scripts.publishBuildCache', LocalRoot::action($request));
        $this->assertSame(
            [self::WORK.'/out-0000000f', BuildCache::hostRef('buildcache/github.com/acme/app:main')],
            LocalRoot::values($request)
        );
        $this->assertSame([], LocalRoot::plain($request));
    }

    /** An operator image exists on no registry the build can reach, so it comes in as a layout. */
    public function test_an_operator_base_is_a_read_only_named_layout_context(): void
    {
        $builder = new BuildCacheBuilder(null);
        $build = LocalRoot::buildDockerfile($builder->buildArgv(
            self::WORK.'/src',
            self::WORK.'/out-0000000f',
            ['context' => '', 'dockerfile' => 'Dockerfile', 'target' => null, 'args' => []],
            ['acme/base:1.2' => ['dir' => self::WORK.'/layout-0000000a', 'digest' => self::DIGEST]]
        ));

        $this->assertSame([['acme/base:1.2', '1.2', self::DIGEST, self::WORK.'/layout-0000000a']], $build['layouts']);
        $export = $builder->exportLayoutArgv('acme/base:1.2', self::WORK.'/layout-0000000a');
        $this->assertSame('build-cache.copyImageToLayout', LocalRoot::action($export));
        $this->assertSame(
            [TestNetwork::LOOPBACK.':5000', TestNetwork::LOOPBACK.':5000/acme/base:1.2', self::WORK.'/layout-0000000a', '1.2'],
            LocalRoot::values($export)
        );
        $this->assertSame([], LocalRoot::plain($export));
        $this->assertSame('latest', BuildCacheBuilder::layoutTag('registry.example.com:5000/acme/base'));
        $index = json_encode(['manifests' => [
            ['digest' => 'sha256:other', 'annotations' => ['org.opencontainers.image.ref.name' => '1.1']],
            ['digest' => 'sha256:wanted', 'annotations' => ['org.opencontainers.image.ref.name' => '1.2']],
        ]]);
        $this->assertSame('sha256:wanted', BuildCacheBuilder::layoutDigest((string) $index, '1.2'));
        $this->assertNull(BuildCacheBuilder::layoutDigest((string) $index, '2'));
    }
}
