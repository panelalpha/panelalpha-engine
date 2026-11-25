<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\Requirement;
use App\Lib\Deploy\Platform\Runtime\RuntimeImageCatalog;
use App\Lib\Deploy\Platform\Runtime\RuntimeRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A pnpm older than 8.3.1 fails every registry request on Node 20 and newer with ERR_INVALID_THIS, so a project that
 * installs with one gets the newest Node it runs on, unless it declared a Node that rules that out.
 */
class NodePnpmCeilingTest extends TestCase
{
    private string $tmpDir;

    private string $catalogue;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().'/node-pnpm-ceiling-'.bin2hex(random_bytes(8));
        mkdir($this->tmpDir, 0o777, true);
        $this->catalogue = $this->tmpDir.'.yaml';
        file_put_contents($this->catalogue, <<<'YAML'
runtimes:
  node:
    default: "22"
    image:
      from: "node:{version}-bookworm-slim"
    versions:
      - version: "18"
      - version: "20"
      - version: "22"
      - version: "24"
YAML);
        RuntimeImageCatalog::flush();
        RuntimeImageCatalog::useConfig($this->catalogue);
    }

    protected function tearDown(): void
    {
        RuntimeImageCatalog::useConfig(null);
        RuntimeImageCatalog::flush();
        exec('rm -rf '.escapeshellarg($this->tmpDir).' '.escapeshellarg($this->catalogue));
    }

    public function test_a_pnpm_6_pin_runs_on_node_18(): void
    {
        $this->project(['packageManager' => 'pnpm@6.32.2'], '5.3');

        $requirement = $this->resolve();

        $this->assertSame('18', $requirement?->version);
        $this->assertSame('pnpm 6.32.2 (fails on Node 20 and newer with ERR_INVALID_THIS)', $requirement?->source);
    }

    public function test_an_engines_pnpm_6_with_a_5_3_lockfile_runs_on_node_18(): void
    {
        $this->project(['engines' => ['pnpm' => '^6.0.0']], '5.3');

        $this->assertSame('18', $this->resolve()?->version);
    }

    public function test_a_pnpm_7_lockfile_without_a_pin_runs_on_node_18(): void
    {
        $this->project([], '5.4');

        $this->assertSame('18', $this->resolve()?->version);
    }

    public function test_an_open_engines_node_floor_is_held_to_node_18(): void
    {
        $this->project(['packageManager' => 'pnpm@7.0.1', 'engines' => ['node' => '>= 12']], '5.4');

        $this->assertSame('18', $this->resolve()?->version);
    }

    public function test_a_declared_node_that_excludes_18_is_kept(): void
    {
        $this->project(['packageManager' => 'pnpm@7.33.0', 'engines' => ['node' => '>=20']], '5.4');

        $this->assertSame('22', $this->resolve()?->version);
    }

    public function test_pnpm_8_3_0_is_held_and_8_3_1_is_not(): void
    {
        $this->project(['packageManager' => 'pnpm@8.3.0'], '6.0');
        $this->assertSame('18', $this->resolve()?->version);

        $this->project(['packageManager' => 'pnpm@8.3.1'], '6.0');
        $this->assertSame('22', $this->resolve()?->version);
    }

    public function test_a_current_pnpm_lockfile_keeps_the_default(): void
    {
        $this->project([], '9.0');

        $this->assertSame('22', $this->resolve()?->version);
    }

    public function test_an_npm_project_keeps_the_default(): void
    {
        file_put_contents($this->tmpDir.'/package.json', json_encode(['engines' => ['pnpm' => '6']]));
        file_put_contents($this->tmpDir.'/package-lock.json', '{}');

        $this->assertSame('22', $this->resolve()?->version);
    }

    /**
     * @param  array<string, mixed>  $package
     */
    private function project(array $package, string $lockfileVersion): void
    {
        file_put_contents($this->tmpDir.'/package.json', json_encode($package + ['name' => 'site']));
        file_put_contents($this->tmpDir.'/pnpm-lock.yaml', "lockfileVersion: {$lockfileVersion}\n");
    }

    private function resolve(): ?Requirement
    {
        return RuntimeRegistry::get('node')->resolve(ProjectContext::at($this->tmpDir));
    }
}
