<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\Images;
use PHPUnit\Framework\TestCase;

/**
 * A bun project whose install compiles a dependency gets a build image with a toolchain.
 *
 * `oven/bun:1` is Debian slim: no python3, no make, no g++, and `oven/bun` publishes no variant that carries
 * them, so the `node:…-bookworm` swap every npm project gets has nothing to land on. Monitoring grouped eleven
 * such failures in one day across the node and nextjs strategies (node-pty, better-sqlite3), each ending in
 * `gyp ERR! find Python`. The bun lockfile is what names them: it lists every resolved package as
 * `"name@version"` and, unlike npm's, records no `hasInstallScript`.
 */
class NodeBunToolchainTest extends TestCase
{
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/bun-toolchain-' . bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    private function write(string $name, string $contents): void
    {
        file_put_contents($this->tmpDir . '/' . $name, $contents);
    }

    /** @param array<string, mixed> $package */
    private function project(array $package, string $bunLock = ''): void
    {
        $this->write('package.json', (string) json_encode($package));
        $this->write('bun.lock', $bunLock);
    }

    public function test_a_bun_lock_naming_a_native_package_needs_the_toolchain(): void
    {
        $this->project(
            ['name' => 'app', 'dependencies' => ['express' => '5.1.0']],
            "{\n  \"lockfileVersion\": 1,\n  \"packages\": {\n"
                . "    \"better-sqlite3\": [\"better-sqlite3@12.6.2\", \"\", {}, \"sha512-abc\"],\n"
                . "  }\n}\n"
        );

        $this->assertTrue(HostNodeBuild::needsBuildToolchain(HostNodeBuild::BUN_IMAGE, $this->tmpDir));
    }

    public function test_a_workspace_dependency_is_found_in_the_lock_not_the_root_manifest(): void
    {
        // elitan/frost: better-sqlite3 is declared in apps/app, and the root manifest names nothing native.
        $this->project(
            ['name' => 'frost', 'workspaces' => ['apps/*']],
            "\"packages\": {\n  \"node-pty\": [\"node-pty@1.1.0\", \"\", {}, \"sha512-abc\"]\n}\n"
        );

        $this->assertTrue(HostNodeBuild::needsBuildToolchain(HostNodeBuild::BUN_IMAGE, $this->tmpDir));
    }

    public function test_the_node_image_follows_the_same_evidence(): void
    {
        $this->project(
            ['dependencies' => ['node-pty' => '^1.1.0']],
            "\"packages\": {\n  \"node-pty\": [\"node-pty@1.1.0\", \"\", {}, \"sha512-abc\"]\n}\n"
        );

        $this->assertStringEndsWith('-bookworm', Images::nodeImage($this->tmpDir));
        $this->assertStringNotContainsString('-slim', Images::nodeImage($this->tmpDir));
    }

    public function test_a_bun_project_compiling_nothing_keeps_the_image_it_had(): void
    {
        $this->project(
            ['dependencies' => ['react' => '^19.0.0']],
            "\"packages\": {\n  \"react\": [\"react@19.0.0\", \"\", {}, \"sha512-abc\"]\n}\n"
        );

        $this->assertFalse(HostNodeBuild::needsBuildToolchain(HostNodeBuild::BUN_IMAGE, $this->tmpDir));
        $this->assertStringEndsWith('-slim', Images::nodeImage($this->tmpDir));
    }

    public function test_only_the_bun_image_needs_the_toolchain_baked_in(): void
    {
        $this->project(['dependencies' => ['node-pty' => '^1.1.0']]);

        // A `node:` tag gets the full variant instead, so its image is never rebuilt for the toolchain.
        $this->assertFalse(HostNodeBuild::needsBuildToolchain('node:22-bookworm', $this->tmpDir));
        $this->assertFalse(HostNodeBuild::needsBuildToolchain(HostNodeBuild::BUN_IMAGE, ''));

        $this->assertTrue(HostNodeBuild::needsBuildToolchain(HostNodeBuild::BUN_IMAGE, $this->tmpDir));
    }

    public function test_the_derived_image_is_still_the_bun_image(): void
    {
        $tag = (string) \App\Lib\Deploy\CacheManager\NodeBuildToolsImage::tag(
            HostNodeBuild::BUN_IMAGE,
            HostNodeBuild::TOOLCHAIN_PACKAGES
        );

        $this->assertTrue(HostNodeBuild::isBunImage(HostNodeBuild::BUN_IMAGE));
        $this->assertTrue(HostNodeBuild::isBunImage($tag));
        $this->assertFalse(HostNodeBuild::isBunImage('node:22-bookworm'));
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
