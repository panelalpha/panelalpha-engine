<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\CacheManager\NodeBuildImage;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\RustBuildTools;
use App\System\Project\Dind;
use App\System\Project\Dind\HostCompile;
use App\System\Project\Dind\Inner\SharedBaseImages;
use App\System\Project\Dind\InnerDocker;
use Tests\TestCase;

/**
 * rust:1-bookworm has no node, npm or pnpm, and a project's own build script that
 * runs one stopped before compiling anything: ccteam-web's `npm install` could
 * not be spawned, bifrost-admin's panicked on "pnpm not found and no pre-built
 * frontend". Neither is an apt package, so the Node toolchain is copied in.
 */
class HostCompileRustNodeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/rust-node-hc-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/crates/web', 0777, true);
        file_put_contents($this->dir.'/Cargo.toml', "[package]\nname = \"app\"\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function buildScript(string $body, string $at = '/crates/web/build.rs'): void
    {
        file_put_contents($this->dir.$at, $body);
    }

    /** @param ?string $nodeTag what ensureNodeBuild() answers; false = must not be asked */
    private function buildImage(string|false|null $nodeTag, ?string $toolsTag = null): string
    {
        $bases = $this->createMock(SharedBaseImages::class);
        if ($toolsTag === null) {
            $bases->expects($this->never())->method('ensureRustBuild');
        } else {
            $bases->expects($this->once())->method('ensureRustBuild')
                ->willReturn($toolsTag);
        }
        if ($nodeTag === false) {
            $bases->expects($this->never())->method('ensureNodeBuild');
        } else {
            $bases->expects($this->once())->method('ensureNodeBuild')
                ->with($toolsTag ?? 'rust:1-bookworm', NodeRuntime::defaultImage())
                ->willReturn($nodeTag);
        }
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('bases')->willReturn($bases);
        $project = $this->createStub(Dind::class);
        $project->method('innerDocker')->willReturn($inner);

        $method = new \ReflectionMethod(HostCompile::class, 'commandRuntimeImage');

        return $method->invoke(
            new HostCompile($project),
            ['strategy' => 'rust', 'image' => ''],
            $this->dir
        );
    }

    public function test_a_member_build_script_that_runs_npm_compiles_with_node(): void
    {
        // ccteam-web's shape, reduced to the line that names npm.
        $this->buildScript("use std::process::Command;\nfn main() { Command::new(\"npm\").arg(\"install\").status().unwrap(); }\n");
        $tag = (string) NodeBuildImage::tag('rust:1-bookworm', NodeRuntime::defaultImage());

        $this->assertSame($tag, $this->buildImage($tag));
    }

    public function test_a_build_script_that_runs_pnpm_compiles_with_node(): void
    {
        // bifrost-admin: "pnpm not found and no pre-built frontend".
        $this->buildScript("fn main() { std::process::Command::new(\"pnpm\").args([\"install\"]).output().ok(); }\n");

        $this->assertNotNull($this->buildImage(NodeBuildImage::tag('rust:1-bookworm', NodeRuntime::defaultImage())));
    }

    public function test_a_shell_step_naming_a_package_manager_is_enough(): void
    {
        $this->buildScript("fn main() { std::process::Command::new(\"sh\").arg(\"-c\").arg(\"npm --prefix web ci\").output(); }\n");

        $this->assertNotNull($this->buildImage(NodeBuildImage::tag('rust:1-bookworm', NodeRuntime::defaultImage())));
    }

    public function test_the_node_toolchain_is_copied_into_the_tools_image_when_both_are_needed(): void
    {
        file_put_contents($this->dir.'/Cargo.lock', "[[package]]\nname = \"cmake\"\nversion = \"1.0.0\"\n");
        $this->buildScript("fn main() { std::process::Command::new(\"npm\").status().unwrap(); }\n");
        $tools = 'panelalpha/build-rust:abc123';

        $tag = NodeBuildImage::tag($tools, NodeRuntime::defaultImage());

        $this->assertSame($tag, $this->buildImage($tag, $tools));
    }

    public function test_falls_back_to_the_cargo_image_when_the_node_image_cannot_be_built(): void
    {
        $this->buildScript("fn main() { std::process::Command::new(\"npm\").status().unwrap(); }\n");

        $this->assertSame('rust:1-bookworm', $this->buildImage(null));
    }

    public function test_a_plain_rust_build_keeps_its_image(): void
    {
        // rust-embed only embeds what the checkout already has: no build script of the project's own.
        $this->buildScript("fn main() { println!(\"cargo:rerun-if-changed=assets\"); }\n");

        $this->assertNull(RustBuildTools::nodeImageFor($this->dir));
        $this->assertSame('rust:1-bookworm', $this->buildImage(false));
    }

    public function test_the_node_image_follows_the_projects_own_node_floor(): void
    {
        $this->buildScript("fn main() { std::process::Command::new(\"npm\").status().unwrap(); }\n");
        file_put_contents($this->dir.'/.nvmrc', "24\n");

        $this->assertSame(NodeRuntime::imageFor($this->dir), RustBuildTools::nodeImageFor($this->dir));
        $this->assertStringStartsWith('node:24', (string) RustBuildTools::nodeImageFor($this->dir));
    }

    public function test_a_build_script_three_levels_down_is_still_read(): void
    {
        mkdir($this->dir.'/crates/a/web', 0777, true);
        $this->buildScript("fn main() { std::process::Command::new(\"npm\").status().unwrap(); }\n", '/crates/a/web/build.rs');

        $this->assertNotNull(RustBuildTools::nodeImageFor($this->dir));
    }

    public function test_no_node_for_a_project_without_a_build_script(): void
    {
        $this->assertNull(RustBuildTools::nodeImageFor($this->dir));
        $this->assertNull(RustBuildTools::nodeImageFor(''));
    }
}
