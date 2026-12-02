<?php

namespace Tests\Unit\Deploy\Dind;

use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\HostCompileFrontendBuildFixtures;

/**
 * The manifest's `frontend_build` in the PHP host frontend pass:
 * false skips it, a command replaces the `build` script and runs even when
 * package.json has none, absent keeps the build-script rule.
 */
class HostCompileFrontendBuildTest extends TestCase
{
    use HostCompileFrontendBuildFixtures;

    public function test_absent_and_no_build_script_runs_nothing(): void
    {
        [$ran, $commands] = $this->runForPhp(['/home/acme/project/package.json' => '{"dependencies":{"jquery":"3.7.1"}}'], null);

        $this->assertFalse($ran);
        $this->assertSame([], $commands);
    }

    public function test_each_manager_builds_its_workspaces_its_own_way(): void
    {
        $this->assertSame('pnpm -r --if-present run build', JsPackageManager::workspacesScriptCommand('pnpm', 'build'));
        $this->assertSame("bun run --filter '*' build", JsPackageManager::workspacesScriptCommand('bun', 'build'));
        $this->assertSame('npm run build --workspaces --if-present', JsPackageManager::workspacesScriptCommand('yarn', 'build'));
    }

    /**
     * Firefly III: the root declares only `workspaces`; `vite build` is resources/assets/v3's own script, so the
     * pass runs `build` across the members.
     */
    public function test_a_workspace_root_without_a_build_script_builds_its_workspaces(): void
    {
        [$ran, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"workspaces":["resources/assets/v3"]}',
            '/home/acme/project/package-lock.json' => '{}',
            '/home/acme/project/resources/assets/v3/package.json' => '{"scripts":{"build":"vite build"}}',
        ], null);

        $this->assertTrue($ran);
        $this->assertCount(1, $commands);
        $this->assertStringEndsWith(' && npm run build --workspaces --if-present', (string) end($commands[0]));
    }

    /**
     * afterlogic/aurora-files: the root's only workspace entry is installed by Composer, so no member is in the
     * checkout the pass reads, and the module that lands there has no `build` script either (its assets come from
     * the root's `js:build`). `npm run build --workspaces` answers a hard `npm error No workspaces found!`, which
     * failed three deploys at the `running` stage.
     */
    public function test_a_workspace_root_whose_members_build_nothing_is_skipped(): void
    {
        [$ran, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"workspaces":["modules/CoreWebclient"]}',
            '/home/acme/project/package-lock.json' => '{}',
        ], null);

        $this->assertFalse($ran);
        $this->assertSame([], $commands);
    }

    /** A member that is there but declares no `build` is nothing to build either. */
    public function test_a_workspace_root_whose_members_have_no_build_script_is_skipped(): void
    {
        [$ran, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"workspaces":["modules/CoreWebclient"]}',
            '/home/acme/project/package-lock.json' => '{}',
            '/home/acme/project/modules/CoreWebclient/package.json' => '{"scripts":{"test":"echo hi"}}',
        ], null);

        $this->assertFalse($ran);
        $this->assertSame([], $commands);
    }

    /** A glob cannot be resolved before the build, so it is assumed to build, as before. */
    public function test_a_glob_workspace_still_runs_the_workspace_build(): void
    {
        [$ran, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"workspaces":["packages/*"]}',
            '/home/acme/project/package-lock.json' => '{}',
        ], null);

        $this->assertTrue($ran);
        $this->assertCount(1, $commands);
        $this->assertStringEndsWith(' && npm run build --workspaces --if-present', (string) end($commands[0]));
    }

    /** Crater: public/build is committed and both lockfiles are stale. */
    public function test_false_skips_the_pass_even_with_a_build_script(): void
    {
        [$ran, $commands] = $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"vite build"}}'], false);

        $this->assertFalse($ran);
        $this->assertSame([], $commands);
    }

    public function test_a_command_without_a_package_json_fails_the_deploy(): void
    {
        $this->expectExceptionMessage('frontend_build');
        $this->runForPhp([], 'yarn install');
    }
}
