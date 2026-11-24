<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fallomai/openui builds with `bun run --cwd client build` and jasonkneen/agent-simulator with `cd web-app && bun run build`;
 * the sub-package has its own dependencies, which the root install never reached, and the build died with
 * `tsc: command not found`.
 */
class SubPackageInstallTest extends TestCase
{
    private string $dir = '';

    private const CLIENT = '{"devDependencies":{"typescript":"^5","vite":"^6"},"scripts":{"build":"tsc && vite build"}}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-sub-install-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function projects(): array
    {
        return [
            'a package the build enters with --cwd' => [
                ['package.json' => '{"scripts":{"build":"bun run --cwd client build","install:client":"cd client && bun install"}}', 'bun.lock' => '{}', 'client/package.json' => self::CLIENT, 'client/bun.lock' => '{}'],
                "(cd 'client' && HUSKY=0 LEFTHOOK=0 CI=1 bun install) && bun run build",
            ],
            'a package the build enters with cd' => [
                ['package.json' => '{"scripts":{"build":"cd web-app && npm run build"}}', 'package-lock.json' => '{}', 'web-app/package.json' => self::CLIENT, 'web-app/package-lock.json' => '{}'],
                "(cd 'web-app' && HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund) && npm run build",
            ],
            'a package entered by a script the build runs' => [
                ['package.json' => '{"scripts":{"build":"npm run build:ui","build:ui":"npm --prefix ./ui run build"}}', 'package-lock.json' => '{}', 'ui/package.json' => self::CLIENT],
                "(cd 'ui' && HUSKY=0 LEFTHOOK=0 CI=1 npm install --no-audit --no-fund) && npm run build",
            ],
            'a workspace member the root install covers' => [
                ['package.json' => '{"workspaces":["client"],"scripts":{"build":"cd client && npm run build"}}', 'package-lock.json' => '{}', 'client/package.json' => self::CLIENT],
                'npm run build',
            ],
            'a package a root install script installs' => [
                ['package.json' => '{"scripts":{"postinstall":"cd client && npm install","build":"cd client && npm run build"}}', 'package-lock.json' => '{}', 'client/package.json' => self::CLIENT],
                'npm run build',
            ],
            'a directory with no dependencies of its own' => [
                ['package.json' => '{"scripts":{"build":"cd docs && node build.js"}}', 'package-lock.json' => '{}', 'docs/package.json' => '{"type":"module"}'],
                'npm run build',
            ],
            'a directory with no package.json' => [
                ['package.json' => '{"scripts":{"build":"tsc && cd dist && zip -r ../app.zip ."}}', 'package-lock.json' => '{}'],
                'npm run build',
            ],
        ];
    }

    /** @param  array<string, string>  $files */
    #[DataProvider('projects')]
    public function test_build_command(array $files, string $expected): void
    {
        $listed = [];
        foreach ($files as $relative => $contents) {
            $path = $this->dir.'/'.$relative;
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0o777, true);
            }
            file_put_contents($path, $contents);
            if (! str_contains($relative, '/')) {
                $listed[strtolower($relative)] = true;
            }
        }

        $partial = ['strategy' => 'node', 'label' => 'Node', 'runtime' => 'node', 'port_hint' => 3000, 'default_build' => '', 'default_start' => 'node index.js'];

        $this->assertSame($expected, NodeRuntime::finalizeProject($partial, $this->dir, $listed)['build_command']);
    }
}
