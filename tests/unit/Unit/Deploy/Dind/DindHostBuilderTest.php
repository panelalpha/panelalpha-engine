<?php

namespace Tests\Unit\Deploy\Dind;

use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\RustRuntimeLibraries;
use App\Lib\Deploy\ProjectCache;
use PHPUnit\Framework\TestCase;
use Tests\Support\DindHostBuilderFixtures;
use Tests\Support\LocalRoot;

/**
 * Build containers run on the account's daemon with a customer's repository
 * mounted in, so the sandboxing asserted here is the security boundary, not a
 * detail — every one of these assertions is something a rootless or Podman
 * implementation would owe as well.
 */
class DindHostBuilderTest extends TestCase
{
    use DindHostBuilderFixtures;

    public function test_standalone_node_compile_writes_node_modules_into_the_project(): void
    {
        $build = LocalRoot::build($this->builder()->nodeBuildArgv(
            $this->account('saasstarterts', '1003:1003'),
            Images::NODE_IMAGE,
            'npm ci', 'npx vite build',
            [],
            false
        ));

        $this->assertContains('/home/saasstarterts/project:/app', $build['mounts']);
        $this->assertContains(ProjectCache::dirFor('saasstarterts').':/var/cache/pa-js', $build['mounts']);
        $this->assertNotContains(
            ProjectCache::dirFor('saasstarterts').'/node_modules:/app/node_modules',
            $build['mounts']
        );
    }

    /** Group Office: the application is www/, the mount is still the whole checkout. */
    public function test_an_app_root_is_the_working_directory_not_the_mount(): void
    {
        $build = LocalRoot::build($this->builder()->nodeBuildArgv(
            $this->account('groupoffice'),
            Images::NODE_IMAGE,
            'npm ci', 'npm run build',
            [],
            true,
            true,
            'www'
        ));

        $this->assertContains('/home/groupoffice/project:/app', $build['mounts']);
        $this->assertSame('/app/www', $build['workdir']);
        $this->assertContains(ProjectCache::dirFor('groupoffice').'/node_modules:/app/www/node_modules', $build['mounts']);
    }

    public function test_the_composer_pass_runs_in_the_app_root(): void
    {
        $build = LocalRoot::build($this->builder()->composerInstallArgv($this->account('groupoffice'), '8.3', null, 'www'));

        $this->assertContains('/home/groupoffice/project:/app', $build['mounts']);
        $this->assertSame('/app/www', $build['workdir']);
    }

    public function test_refuses_a_project_dir_outside_home_project(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->builder()->nodeBuildArgv(
            new EngineAccount('evil', '/srv/evil'),
            Images::NODE_IMAGE,
            'npm ci', 'npm run build'
        );
    }

    public function test_refuses_an_unsafe_image_reference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->builder()->nodeBuildArgv(
            $this->account('landingpagebolt'),
            'node:20; rm -rf /',
            'npm ci', 'npm run build'
        );
    }

    public function test_a_command_runtime_runs_its_commands_without_node_modules_reuse(): void
    {
        $build = LocalRoot::build($this->builder()->nodeBuildArgv($this->account('pyapp'), 'python:3.12-slim', 'pip install -r requirements.txt', '', [], false, false));

        $this->assertSame([], $build['entrypoint']);
        $this->assertSame(['sh', '-c'], array_slice($build['argv'], 0, 2));
        $this->assertStringEndsWith("' EXIT; pip install -r requirements.txt", $build['argv'][2]);
    }

    public function test_a_rust_library_step_runs_its_script_on_the_checkout(): void
    {
        $build = LocalRoot::build($this->builder()->rustLibrariesArgv($this->account('rustapp'), 'rust:1-bookworm', RustRuntimeLibraries::BUNDLE));

        $this->assertStringEndsWith("' EXIT; ".RustRuntimeLibraries::script(RustRuntimeLibraries::BUNDLE), $build['argv'][2]);
        $this->assertContains('/home/rustapp/project:/app', $build['mounts']);
    }

    public function test_a_rust_library_step_it_does_not_know_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->builder()->rustLibrariesArgv($this->account('rustapp'), 'rust:1-bookworm', 'rm -rf /');
    }

    /** The account's daemon would create a cache its container does not mount as root, which the build cannot write. */
    public function test_without_the_project_cache_a_build_mounts_only_the_checkout_and_caches_in_tmp(): void
    {
        $build = LocalRoot::build($this->builder()->withoutProjectCache()->nodeBuildArgv(
            $this->account('oldacct'),
            Images::NODE_IMAGE,
            'npm ci', 'npm run build'
        ));

        $this->assertSame(['/home/oldacct/project:/app'], $build['mounts']);
        $this->assertSame('/tmp/pa-js/npm', $build['environment']['npm_config_cache']);
    }

    public function test_without_the_project_cache_a_site_build_and_a_rust_step_mount_only_the_checkout(): void
    {
        $builder = $this->builder()->withoutProjectCache();
        $site = LocalRoot::build($builder->siteBuildArgv($this->account('oldacct'), 'hugomods/hugo:exts', '', 'hugo'));
        $rust = LocalRoot::build($builder->rustLibrariesArgv($this->account('oldacct'), 'rust:1-bookworm', 'check'));

        $this->assertSame(['/home/oldacct/project:/app'], $site['mounts']);
        $this->assertSame(['/home/oldacct/project:/app'], $rust['mounts']);
        $this->assertSame('/tmp/pa-js/cargo', $rust['environment']['CARGO_HOME']);
    }

    public function test_refuses_a_build_with_nothing_to_run(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->builder()->nodeBuildArgv(
            $this->account('landingpagebolt'),
            Images::NODE_IMAGE,
            '', ''
        );
    }

    public function test_composer_uses_the_composer_image_not_bare_php_cli(): void
    {
        $build = LocalRoot::build($this->builder()->composerInstallArgv($this->account('acme-shop')));

        $this->assertSame(Images::COMPOSER_IMAGE, $build['image']);
        $this->assertSame(['sh'], $build['entrypoint']);
        $this->assertStringEndsWith("' EXIT; composer install --no-dev --no-interaction --no-scripts --no-plugins --ignore-platform-reqs", $build['argv'][1]);
        $this->assertContains('/home/acme-shop/project:/app', $build['mounts']);
        $this->assertSame('acme-shop', $build['account']);
    }

    public function test_composer_rejects_paths_outside_home_project(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->builder()->composerInstallArgv(new EngineAccount('acme', '/srv/acme'));
    }
}
