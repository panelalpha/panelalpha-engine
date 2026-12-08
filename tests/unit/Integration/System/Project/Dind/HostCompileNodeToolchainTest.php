<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\CacheManager\NodeBuildToolsImage;
use App\Lib\Deploy\Dind\DindImageStore;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\HostCompile;
use App\System\Project\Dind\Inner\HostCommands;
use App\System\Project\Dind\Inner\SharedBaseImages;
use App\System\Project\Dind\InnerDocker;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * The bun build image has no python3, make or g++, and `oven/bun` publishes no variant that carries them: unlike a
 * `node:` tag there is no full image to move to. So the toolchain is baked into a derived image built on the host,
 * which is the only place it can come from — the host compile container runs as the account's uid, and apt-get
 * there stops on the dpkg lock.
 */
class HostCompileNodeToolchainTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/node-toolchain-hc-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @param array<string, mixed> $package */
    private function project(array $package, string $lock): void
    {
        file_put_contents($this->dir . '/package.json', (string) json_encode($package));
        file_put_contents($this->dir . '/bun.lock', $lock);
    }

    private function nativeProject(): void
    {
        $this->project(
            ['dependencies' => ['react' => '^19.0.0']],
            "\"packages\": {\n  \"node-pty\": [\"node-pty@1.1.0\", \"\", {}, \"sha512-abc\"]\n}\n"
        );
    }

    public function test_a_bun_project_compiling_a_dependency_runs_in_the_toolchain_image(): void
    {
        $this->nativeProject();
        $tag = (string) NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES);

        $this->assertSame($tag, $this->compileImage($tag));
    }

    public function test_a_plain_bun_project_never_builds_a_toolchain_image(): void
    {
        $this->project(
            ['dependencies' => ['react' => '^19.0.0']],
            "\"packages\": {\n  \"react\": [\"react@19.0.0\", \"\", {}, \"sha512-abc\"]\n}\n"
        );

        $this->assertSame(HostNodeBuild::BUN_IMAGE, $this->compileImage(false));
    }

    public function test_the_bun_image_stays_when_the_toolchain_image_fails(): void
    {
        $this->nativeProject();

        $this->assertSame(HostNodeBuild::BUN_IMAGE, $this->compileImage(null));
    }

    public function test_toolchain_image_is_built_on_the_host_when_missing(): void
    {
        [$bases, $commands] = $this->bases(hostHasImage: false);

        $tag = $bases->ensureNodeBuildTools(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES);

        $this->assertSame(NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES), $tag);
        $this->assertCount(1, $commands->built);
        $this->assertStringContainsString(LocalRoot::CLIENT.' lines.buildToolsImage -- '.$tag.' pull', $commands->built[0]);
        $this->assertStringContainsString(' oven/bun:1 3 g++ make python3;', $commands->built[0]);
    }

    public function test_toolchain_image_already_on_the_host_is_not_rebuilt(): void
    {
        [$bases, $commands] = $this->bases(hostHasImage: true);

        $this->assertNotNull($bases->ensureNodeBuildTools(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES));
        $this->assertSame([], $commands->built);
    }

    /** bldrs-ai/Share's version stamp runs `git rev-parse`, and the bun image has no full variant to move to. */
    public function test_a_bun_compile_missing_git_retries_in_the_bun_image_with_git(): void
    {
        $tag = (string) NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, ['git']);

        $this->assertSame($tag, $this->retryImage(
            HostNodeBuild::BUN_IMAGE,
            'Error: Executable not found in $PATH: "git"',
            ['git'],
            $tag
        ));
    }

    /** The node-gyp toolchain the first compile needed stays in the image the retry builds. */
    public function test_a_toolchain_bun_compile_missing_git_keeps_the_toolchain(): void
    {
        $toolchain = (string) NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES);
        $packages = [...HostNodeBuild::TOOLCHAIN_PACKAGES, 'git'];
        $tag = (string) NodeBuildToolsImage::tag(HostNodeBuild::BUN_IMAGE, $packages);

        $this->assertSame($tag, $this->retryImage($toolchain, '/bin/sh: 1: git: not found', $packages, $tag));
    }

    public function test_a_bun_compile_failing_on_its_own_code_is_not_retried(): void
    {
        $this->assertNull($this->retryImage(HostNodeBuild::BUN_IMAGE, 'error: Could not resolve "./missing"', false, null));
    }

    public function test_a_bun_compile_stays_failed_when_the_image_with_the_tool_cannot_be_built(): void
    {
        $this->assertNull($this->retryImage(HostNodeBuild::BUN_IMAGE, 'sh: 1: xz: not found', ['xz-utils'], null));
    }

    public function test_a_bad_package_name_creates_no_image(): void
    {
        $this->assertNull(NodeBuildToolsImage::dockerfile(HostNodeBuild::BUN_IMAGE, ['python3; rm -rf /']));
        $this->assertNull(NodeBuildToolsImage::dockerfile(HostNodeBuild::BUN_IMAGE, []));
    }

    /** @param string|false|null $tag what ensureNodeBuildTools() answers; false = must not be asked */
    private function compileImage(string|false|null $tag): string
    {
        $bases = $this->createMock(SharedBaseImages::class);
        if ($tag === false) {
            $bases->expects($this->never())->method('ensureNodeBuildTools');
        } else {
            $bases->expects($this->once())->method('ensureNodeBuildTools')
                ->with(HostNodeBuild::BUN_IMAGE, HostNodeBuild::TOOLCHAIN_PACKAGES)
                ->willReturn($tag);
        }
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('bases')->willReturn($bases);
        $project = $this->createStub(Dind::class);
        $project->method('innerDocker')->willReturn($inner);

        $method = new \ReflectionMethod(HostCompile::class, 'withNodeToolchain');

        return $method->invoke(new HostCompile($project), HostNodeBuild::BUN_IMAGE, $this->dir);
    }

    /**
     * The image a failed compile in $image is retried in.
     *
     * @param  list<string>|false  $packages  what ensureNodeBuildTools() is asked for; false = must not be asked
     */
    private function retryImage(string $image, string $failure, array|false $packages, ?string $tag): ?string
    {
        $bases = $this->createMock(SharedBaseImages::class);
        if ($packages === false) {
            $bases->expects($this->never())->method('ensureNodeBuildTools');
        } else {
            $bases->expects($this->once())->method('ensureNodeBuildTools')
                ->with(HostNodeBuild::BUN_IMAGE, $packages)
                ->willReturn($tag);
        }
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('bases')->willReturn($bases);
        $project = $this->createStub(Dind::class);
        $project->method('innerDocker')->willReturn($inner);

        $method = new \ReflectionMethod(HostCompile::class, 'toolchainImageAfter');

        return $method->invoke(new HostCompile($project), new \Exception($failure), $image);
    }

    /** @return array{SharedBaseImages, object} */
    private function bases(bool $hostHasImage, bool $buildFails = false): array
    {
        $commands = new class {
            /** @var list<string> */
            public array $built = [];
        };

        $system = $this->createStub(System::class);
        if ($hostHasImage) {
            $system->method('execOnHost')->willReturn('');
        } else {
            $system->method('execOnHost')->willThrowException(new \Exception('No such image'));
        }
        $project = $this->createStub(Dind::class);
        $project->method('system')->willReturn($system);

        $inner = $this->createStub(InnerDocker::class);
        $host = $this->createStub(HostCommands::class);
        $host->method('cancellable')->willReturnCallback(
            function (array $argv) use ($commands, $buildFails): void {
                if ($buildFails) {
                    throw new \Exception('E: Unable to locate package python3');
                }
                $commands->built[] = implode(' ', $argv);
            }
        );
        $inner->method('host')->willReturn($host);
        $inner->method('imageStore')->willReturn(new DindImageStore());
        $inner->method('dind')->willReturn($project);

        return [new SharedBaseImages($inner), $commands];
    }
}
