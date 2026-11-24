<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use Tests\Support\TestNetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A bun project runs in bun's image, which has no npx or npm, so a recipe's start default is started with bunx.
 */
class BunStartCommandTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-bun-start-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, string>, 2: string}>
     */
    public static function projects(): array
    {
        $next = ['strategy' => 'nextjs', 'label' => 'Next.js', 'runtime' => 'node', 'port_hint' => 3000, 'default_build' => 'npx next build', 'default_start' => 'npx next start -H '.TestNetwork::ANY.' -p 3000'];

        return [
            'bun project on the recipe default' => [$next, ['package.json' => '{"scripts":{"build":"next build"}}', 'bun.lock' => '{}'], 'bunx next start -H '.TestNetwork::ANY.' -p 3000'],
            'bun workspace app on the recipe default' => [$next + ['workspace_relative' => 'apps/web'], ['package.json' => '{"workspaces":["apps/*"]}', 'bun.lockb' => 'x'], "cd 'apps/web' && bunx next start -H ".TestNetwork::ANY." -p 3000"],
            'bun project with its own start script' => [$next, ['package.json' => '{"scripts":{"start":"next start"}}', 'bun.lock' => '{}'], 'bun run start'],
            'npm project keeps npx' => [$next, ['package.json' => '{"scripts":{"build":"next build"}}', 'package-lock.json' => '{}'], 'npx next start -H '.TestNetwork::ANY.' -p 3000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $partial
     * @param  array<string, string>  $files
     */
    #[DataProvider('projects')]
    public function test_start_command(array $partial, array $files, string $expected): void
    {
        $listed = [];
        foreach ($files as $name => $contents) {
            file_put_contents($this->dir.'/'.$name, $contents);
            $listed[strtolower($name)] = true;
        }

        $resolved = NodeRuntime::finalizeProject($partial, $this->dir, $listed);

        $this->assertSame($expected, $resolved['start_command']);
    }
}
