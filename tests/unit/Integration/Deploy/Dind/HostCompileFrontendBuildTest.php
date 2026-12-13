<?php

namespace Tests\Integration\Deploy\Dind;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\YarnPath;
use App\System\Project\Dind\HostCompile;
use App\System\Project\Dind\Inner\SharedBaseImages;
use PHPUnit\Framework\TestCase;
use Tests\Support\HostCompileFrontendBuildFixtures;
use Tests\Support\LocalRoot;

/**
 * The manifest's `frontend_build` in the PHP host frontend pass:
 * false skips it, a command replaces the `build` script and runs even when
 * package.json has none, absent keeps the build-script rule.
 */
class HostCompileFrontendBuildTest extends TestCase
{
    use HostCompileFrontendBuildFixtures;

    public function test_absent_runs_the_build_script_as_before(): void
    {
        [$ran, $commands] = $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"vite build"}}'], null);

        $this->assertTrue($ran);
        $this->assertCount(1, $commands);
        $this->assertStringEndsWith(' && npm run build', LocalRoot::buildScript($commands[0]));
    }

    /**
     * Firefly III: the root package.json only declares `workspaces` (and a
     * patch-package postinstall); `vite build` is resources/assets/v3's own
     * script, so the workspaces are what builds (or every page fails on
     * ViteManifestNotFoundException).
     */
    public function test_a_workspace_root_without_a_build_script_builds_its_workspaces(): void
    {
        [$ran, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"scripts":{"postinstall":"patch-package --error-on-fail"},'
                .'"workspaces":["resources/assets/v3"]}',
            '/home/acme/project/package-lock.json' => '{}',
            '/home/acme/project/resources/assets/v3/package.json' => '{"scripts":{"build":"vite build"}}',
        ], null);

        $this->assertTrue($ran);
        $this->assertCount(1, $commands);
        $this->assertStringEndsWith(' && npm run build --workspaces --if-present', LocalRoot::buildScript($commands[0]));
    }

    /**
     * afterlogic/aurora-files: the root's only workspace entry is installed by Composer, so no member is in the
     * checkout the pass reads, and the module that lands there has no `build` script either (its assets come from
     * the root's `js:build`). `npm run build --workspaces` answers a hard `npm error No workspaces found!`.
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
        $this->assertStringEndsWith(' && npm run build --workspaces --if-present', LocalRoot::buildScript($commands[0]));
    }

    /** TuraIDC: the workspace's VitePress docs in docs-web/ do not compile, and the PHP app never serves them. */
    public function test_a_workspace_build_leaves_the_documentation_site_out(): void
    {
        $dir = sys_get_temp_dir().'/php-workspace-docs-'.bin2hex(random_bytes(4));
        $files = [
            'package.json' => '{"name":"turaidc","private":true,"packageManager":"pnpm@11.13.1"}',
            'pnpm-workspace.yaml' => "packages:\n  - docs-web\n  - frontend-admin-v3\n",
            'docs-web/package.json' => '{"name":"turaidc-docs-web","scripts":{"build":"vitepress build"},"devDependencies":{"vitepress":"^1.6.4"}}',
            'docs-web/.vitepress/config.mts' => "export default {};\n",
            'frontend-admin-v3/package.json' => '{"name":"turaidc-admin-v3","scripts":{"build":"vite build"}}',
        ];
        foreach ($files as $relative => $contents) {
            @mkdir(dirname($dir.'/'.$relative), 0777, true);
            file_put_contents($dir.'/'.$relative, $contents);
        }
        try {
            $build = (new \ReflectionMethod(HostCompile::class, 'workspaceBuild'))
                ->invoke(new HostCompile($this->project($this->system([]))), null, $dir, 'pnpm');
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }

        $this->assertSame("pnpm -r --if-present --filter '!turaidc-docs-web' run build", $build);
    }

    /**
     * grocy: no scripts at all, and `yarn install` into public/packages is
     * the build. It sits after the cache-gated install, so it runs on a
     * node_modules cache hit too, when a re-cloned checkout lost the assets.
     */
    public function test_a_command_runs_without_any_script_and_outside_the_cache_gate(): void
    {
        [$ran, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"dependencies":{"bootstrap":"4.6.2"}}',
            '/home/acme/project/yarn.lock' => '',
        ], 'yarn install');

        $this->assertTrue($ran);
        $this->assertCount(1, $commands);
        $script = LocalRoot::buildScript($commands[0]);
        $this->assertStringEndsWith('; fi; } && echo "'.HostNodeBuild::INSTALLED_MARKER.'" && yarn install', $script);
        $this->assertStringNotContainsString('run build', $script);
    }

    public function test_a_command_replaces_the_build_script(): void
    {
        [, $commands] = $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"vite build"}}'], 'npm run production');

        $script = LocalRoot::buildScript($commands[0]);
        $this->assertStringEndsWith(' && npm run production', $script);
        $this->assertStringNotContainsString('npm run build', $script);
    }

    /**
     * selfoss: postinstall runs `npm run install-dependencies`, which ends in
     * `composer install`, and a Node-only image exits 127 on it.
     */
    public function test_a_script_calling_composer_builds_in_the_php_image_with_node(): void
    {
        $package = json_encode(['scripts' => [
            'postinstall' => 'npm run install-dependencies',
            'install-dependencies' => 'npm run install-dependencies:client && npm run install-dependencies:server',
            'install-dependencies:client' => 'npm ci --prefix client/',
            'install-dependencies:server' => 'composer install',
            'build' => 'npm run --prefix client build',
        ]]);
        $bases = $this->createMock(SharedBaseImages::class);
        $bases->expects($this->once())->method('ensureNodeBuild')
            ->with('panelalpha/php:8.3-apache-bookworm-paXXXX', $this->stringStartsWith('node:'))
            ->willReturn('panelalpha/build-node:php-pa12345678');
        $bases->method('ensureOnHost')->willReturn(true);

        [, $commands] = $this->runForPhp(
            ['/home/acme/project/package.json' => (string) $package],
            null,
            'panelalpha/php:8.3-apache-bookworm-paXXXX',
            $bases
        );

        $this->assertSame('panelalpha/build-node:php-pa12345678', LocalRoot::build($commands[0])['image']);
    }

    /** OSPOS: `build` is `gulp default`, and a gulp task runs `composer licenses`. */
    public function test_a_gulp_task_calling_composer_builds_in_the_php_image_with_node(): void
    {
        $bases = $this->createMock(SharedBaseImages::class);
        $bases->expects($this->once())->method('ensureNodeBuild')
            ->willReturn('panelalpha/build-node:php-pa12345678');
        $bases->method('ensureOnHost')->willReturn(true);

        [, $commands] = $this->runForPhp(
            [
                '/home/acme/project/package.json' => '{"scripts":{"build":"gulp default","gulp":"gulp"}}',
                '/home/acme/project/gulpfile.js' => "gulp.task('update-licenses', function () {\n"
                    ."    return Promise.all([run_completion(run('composer licenses --format=json --no-dev > public/license/composer.LICENSES').exec())]);\n});\n",
            ],
            null,
            'panelalpha/php:8.3-apache-bookworm-paXXXX',
            $bases
        );

        $this->assertSame('panelalpha/build-node:php-pa12345678', LocalRoot::build($commands[0])['image']);
    }

    public function test_a_frontend_that_never_calls_php_keeps_the_node_image(): void
    {
        $bases = $this->createMock(SharedBaseImages::class);
        $bases->expects($this->never())->method('ensureNodeBuild');

        [, $commands] = $this->runForPhp(
            ['/home/acme/project/package.json' => '{"scripts":{"build":"vite build","postinstall":"patch-package"}}'],
            null,
            'panelalpha/php:8.3-apache-bookworm-paXXXX',
            $bases
        );

        $this->assertNotSame('panelalpha/php:8.3-apache-bookworm-paXXXX', LocalRoot::build($commands[0])['image']);
    }

    /**
     * Yarn PnP's link step deletes node_modules, which here is the isolated
     * bind mount: `EBUSY: rmdir '/app/node_modules'` (arcanis/secretsanta).
     */
    public function test_yarn_pnp_installs_into_node_modules_when_it_is_isolated(): void
    {
        [, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"packageManager":"yarn@4.5.1","scripts":{"build":"vite build"}}',
            '/home/acme/project/yarn.lock' => "__metadata:\n  version: 8\n",
        ], null);

        $this->assertSame('node-modules', LocalRoot::build($commands[0])['environment']['YARN_NODE_LINKER'] ?? null);
        $this->assertContains('/var/cache/panelalpha/projects/acme/node_modules:/app/node_modules', LocalRoot::build($commands[0])['mounts']);
    }

    /** An account container made before the project cache existed: its daemon would create the source as root. */
    public function test_an_account_without_the_project_cache_builds_with_only_its_checkout_mounted(): void
    {
        $this->cacheMounted = false;

        [, $commands] = $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"vite build"}}'], null);

        $this->assertSame(['/home/acme/project:/app'], LocalRoot::build($commands[0])['mounts']);
        $this->assertSame('/tmp/pa-js/npm', LocalRoot::build($commands[0])['environment']['npm_config_cache']);
    }

    /**
     * A host-run Express app on Yarn 4 with no .yarnrc.yml: PnP wrote .pnp.cjs
     * and no node_modules, and the deploy failed "Install finished but
     * node_modules is missing". That compile keeps node_modules in the project.
     */
    public function test_yarn_pnp_installs_into_node_modules_for_a_host_run_app_too(): void
    {
        $system = $this->system([
            '/home/acme/project/package.json' => '{"packageManager":"yarn@4.5.1","dependencies":{"express":"^4.21.0"}}',
            '/home/acme/project/yarn.lock' => "__metadata:\n  version: 8\n",
        ]);
        $compile = new HostCompile($this->project($system));

        (new \ReflectionMethod(HostCompile::class, 'runContainer'))->invoke(
            $compile,
            '/home/acme/project',
            'node:22-bookworm',
            'yarn install --immutable',
            '',
            [],
            false,
            true,
            ''
        );

        $this->assertSame('node-modules', LocalRoot::build($system->commands[0])['environment']['YARN_NODE_LINKER'] ?? null);
        $this->assertNotContains('/var/cache/panelalpha/projects/acme/node_modules:/app/node_modules', LocalRoot::build($system->commands[0])['mounts']);
    }

    /** oppia: `yarn-path "../oppia_tools/yarn-1.22.15/bin/yarn"` died on MODULE_NOT_FOUND before `yarn install` ran. */
    public function test_a_yarn_path_outside_the_checkout_is_not_followed(): void
    {
        $this->assertSame('1', $this->yarnBuildEnvironment([
            '/home/acme/project/.yarnrc' => "yarn-path \"../oppia_tools/yarn-1.22.15/bin/yarn\"\n",
        ])[YarnPath::IGNORE_ENV] ?? null);
    }

    public function test_a_yarn_path_missing_from_the_checkout_is_not_followed(): void
    {
        $this->assertSame('1', $this->yarnBuildEnvironment([
            '/home/acme/project/.yarnrc.yml' => "yarnPath: .yarn/releases/yarn-4.5.1.cjs\n",
        ])[YarnPath::IGNORE_ENV] ?? null);
    }

    public function test_a_yarn_release_committed_in_the_checkout_keeps_running(): void
    {
        $this->assertArrayNotHasKey(YarnPath::IGNORE_ENV, $this->yarnBuildEnvironment([
            '/home/acme/project/.yarnrc' => "yarn-path .yarn/releases/yarn-1.22.19.cjs\n",
            '/home/acme/project/.yarn/releases/yarn-1.22.19.cjs' => '// yarn',
        ]));
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    private function yarnBuildEnvironment(array $files): array
    {
        [, $commands] = $this->runForPhp($files + [
            '/home/acme/project/package.json' => '{"scripts":{"build":"webpack"}}',
            '/home/acme/project/yarn.lock' => "# yarn lockfile v1\n",
        ], null);

        return LocalRoot::build($commands[0])['environment'];
    }

    public function test_a_project_linker_other_than_pnp_is_left_alone(): void
    {
        [, $commands] = $this->runForPhp([
            '/home/acme/project/package.json' => '{"packageManager":"yarn@4.5.1","scripts":{"build":"vite build"}}',
            '/home/acme/project/.yarnrc.yml' => "nodeLinker: node-modules\n",
            '/home/acme/project/yarn.lock' => "__metadata:\n  version: 8\n",
        ], null);

        $this->assertArrayNotHasKey('YARN_NODE_LINKER', LocalRoot::build($commands[0])['environment']);
    }

    /**
     * Chamilo: webpack SIGKILLed by the memory cgroup prints nothing, and the
     * deploy reported the tail of yarn's successful output as the cause.
     */
    public function test_a_build_killed_with_status_137_says_it_ran_out_of_memory(): void
    {
        try {
            $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"encore production"}}'], null, exit: 137);
            $this->fail('the build should have failed');
        } catch (\Exception $e) {
            $this->assertStringStartsWith('The host build container ran out of memory', $e->getMessage());
            $this->assertMatchesRegularExpression('/limit of \d+ MB/', $e->getMessage());
            $this->assertStringContainsString('Running webpack', $e->getMessage());
            $this->assertStringContainsString(
                'DEPLOY_BUILD_MEMORY',
                (string) DeployFailureExplainer::explain($e->getMessage())
            );
        }
    }

    /** yarn 4 exits 129 without a word; the build script's own OOM report is what says so. */
    public function test_an_oom_kill_reported_by_the_build_script_says_it_ran_out_of_memory(): void
    {
        try {
            $this->runForPhp(
                ['/home/acme/project/package.json' => '{"scripts":{"build":"encore production"}}'],
                null,
                exit: 129,
                stderr: DindHostBuilder::OOM_REPORT."\n"
            );
            $this->fail('the build should have failed');
        } catch (\Exception $e) {
            $this->assertStringStartsWith('The host build container ran out of memory', $e->getMessage());
        }
    }

    /** The script's report of a kill while the container was below its limit names the server, not DEPLOY_BUILD_MEMORY. */
    public function test_a_server_oom_reported_by_the_build_script_names_the_server(): void
    {
        try {
            $this->runForPhp(
                ['/home/acme/project/package.json' => '{"scripts":{"build":"encore production"}}'],
                null,
                exit: 137,
                stderr: DindHostBuilder::SERVER_OOM_REPORT."\n"
            );
            $this->fail('the build should have failed');
        } catch (\Exception $e) {
            $this->assertStringStartsWith('The server ran out of memory during the host build', $e->getMessage());
            $this->assertStringNotContainsString('The host build container ran out of memory', $e->getMessage());
            $this->assertSame('server-out-of-memory', DeployFailureExplainer::match($e->getMessage())['rule'] ?? null);
        }
    }

    public function test_the_host_build_script_reports_an_oom_kill(): void
    {
        [, $commands] = $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"vite build"}}'], null);

        $script = LocalRoot::buildScript($commands[0]);
        $this->assertStringStartsWith("trap '", $script);
        $this->assertStringContainsString('/sys/fs/cgroup/memory.events', $script);
    }

    public function test_any_other_failure_keeps_the_builds_own_output(): void
    {
        try {
            $this->runForPhp(['/home/acme/project/package.json' => '{"scripts":{"build":"encore production"}}'], null, exit: 1);
            $this->fail('the build should have failed');
        } catch (\Exception $e) {
            $this->assertSame('Running webpack ...', $e->getMessage());
        }
    }
}
