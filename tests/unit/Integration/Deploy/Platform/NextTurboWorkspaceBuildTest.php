<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\DetectProjectStrategy;
use PHPUnit\Framework\TestCase;

/**
 * GROWI (github.com/growilabs/growi):
 * a pnpm/turbo monorepo whose Next app in apps/app imports `workspace:` packages
 * (@growi/core, @growi/ui, …) that only exist as `dist/` after their own build.
 * The root package.json has no `build` script, so the recipe fell back to
 * `next build` in apps/app, Next loaded next.config.ts, that file imported
 *
 * @growi/core, and the deploy died on
 *
 *   Cannot find module '/app/apps/app/node_modules/@growi/core/dist/index.cjs'
 *
 * The repository's own turbo task graph (apps/app/turbo.json: `build` depends on
 * `^build` and on its generated styles) is what builds them.
 */
class NextTurboWorkspaceBuildTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pa-next-turbo-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/apps/app', 0777, true);
        mkdir($this->dir.'/packages/core', 0777, true);

        file_put_contents($this->dir.'/pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
        file_put_contents($this->dir.'/turbo.json', json_encode([
            'tasks' => ['build' => ['outputs' => ['dist/**']]],
        ]));
        file_put_contents($this->dir.'/package.json', json_encode([
            'name' => 'growi',
            'private' => true,
            'packageManager' => 'pnpm@11.1.1',
            'devDependencies' => ['turbo' => '^2.9.16'],
        ]));
        file_put_contents($this->dir.'/pnpm-workspace.yaml', "packages:\n  - 'apps/*'\n  - 'packages/*'\n");

        file_put_contents($this->dir.'/apps/app/package.json', json_encode([
            'name' => '@growi/app',
            'scripts' => ['build' => 'next build', 'start' => 'next start'],
            'dependencies' => ['next' => '16.4.6', 'react' => '19.0.0', '@growi/core' => 'workspace:^'],
        ]));
        file_put_contents($this->dir.'/apps/app/next.config.ts', "import { foo } from '@growi/core';\nexport default {};\n");
        file_put_contents($this->dir.'/apps/app/turbo.json', json_encode([
            'extends' => ['//'],
            'tasks' => ['build' => ['dependsOn' => ['^build']]],
        ]));

        file_put_contents($this->dir.'/packages/core/package.json', json_encode([
            'name' => '@growi/core',
            'scripts' => ['build' => 'vite build'],
            'main' => 'dist/index.cjs',
            'module' => 'dist/index.js',
            'exports' => ['.' => ['import' => './dist/index.js', 'require' => './dist/index.cjs']],
        ]));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_the_app_is_built_through_turbo_when_its_workspace_dependencies_are_not_built(): void
    {
        $decision = DetectProjectStrategy::detect($this->dir);

        $this->assertSame('nextjs', $decision['strategy']);
        $this->assertSame('apps/app', $decision['workspace_relative']);
        $this->assertSame("pnpm exec turbo run build --filter='@growi/app'", $decision['build_command']);
    }

    public function test_a_built_workspace_dependency_leaves_the_framework_default_alone(): void
    {
        mkdir($this->dir.'/packages/core/dist', 0777, true);
        file_put_contents($this->dir.'/packages/core/dist/index.cjs', "module.exports = {};\n");

        $decision = DetectProjectStrategy::detect($this->dir);

        $this->assertSame("cd 'apps/app' && npx next build", $decision['build_command']);
    }

    public function test_a_repository_without_turbo_keeps_the_framework_default(): void
    {
        file_put_contents($this->dir.'/package.json', json_encode([
            'name' => 'growi',
            'private' => true,
            'packageManager' => 'pnpm@11.1.1',
        ]));
        unlink($this->dir.'/turbo.json');

        $decision = DetectProjectStrategy::detect($this->dir);

        $this->assertSame("cd 'apps/app' && npx next build", $decision['build_command']);
    }

    public function test_a_workspace_dependency_with_no_build_script_is_not_built_by_turbo(): void
    {
        file_put_contents($this->dir.'/packages/core/package.json', json_encode([
            'name' => '@growi/core',
            'main' => 'dist/index.cjs',
        ]));

        $decision = DetectProjectStrategy::detect($this->dir);

        $this->assertSame("cd 'apps/app' && npx next build", $decision['build_command']);
    }

    public function test_a_root_build_script_still_wins(): void
    {
        file_put_contents($this->dir.'/package.json', json_encode([
            'name' => 'growi',
            'private' => true,
            'packageManager' => 'pnpm@11.1.1',
            'scripts' => ['build' => 'turbo run build'],
            'devDependencies' => ['turbo' => '^2.9.16'],
        ]));

        $decision = DetectProjectStrategy::detect($this->dir);

        $this->assertSame('pnpm exec turbo run build --filter=@growi/app...', $decision['build_command']);
    }
}
