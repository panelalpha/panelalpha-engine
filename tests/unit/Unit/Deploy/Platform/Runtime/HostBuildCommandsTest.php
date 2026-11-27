<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\Lib\Deploy\Platform\Runtime\HostBuildCommands;
use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use App\Lib\Deploy\Platform\Runtime\RustRuntime;
use App\System\Privileged\BuildCommands;
use App\System\Privileged\BuildStep;
use PHPUnit\Framework\TestCase;

/**
 * What the engine wrote around a project's install and build reaches the root broker as the options it writes it for,
 * and every byte of the project's own text stays a command.
 */
class HostBuildCommandsTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        if ($this->dir !== '') {
            exec('rm -rf '.escapeshellarg($this->dir));
        }
    }

    public function test_the_install_environment_is_a_flag_and_the_install_its_command(): void
    {
        $commands = HostBuildCommands::of(JsPackageManager::installCommand('npm', ['package-lock.json' => true]), 'npm run build');

        $this->assertSame(['', true, false], [$commands->corepack, $commands->ciInstallEnv, $commands->ignoreYarnPath]);
        $this->assertEquals([BuildStep::command('npm ci --no-audit --no-fund')], $commands->install);
        $this->assertEquals([BuildStep::command('npm run build')], $commands->build);
        $this->assertFalse($commands->keepLockfiles || $commands->legacyOpenssl);
    }

    public function test_corepack_is_the_pnpm_it_prepares_or_its_shims(): void
    {
        $pnpm = HostBuildCommands::of(JsPackageManager::installCommand('pnpm', ['pnpm-lock.yaml' => true], ['packageManager' => 'pnpm@9.15.0']), '');
        $yarn = HostBuildCommands::of(JsPackageManager::installCommand('yarn', ['yarn.lock' => true]), '');

        $this->assertSame('pnpm@9.15.0', $pnpm->corepack);
        $this->assertEquals([BuildStep::command('pnpm install --frozen-lockfile')], $pnpm->install);
        $this->assertSame(BuildCommands::COREPACK_ENABLED, $yarn->corepack);
        $this->assertTrue($yarn->ciInstallEnv);
        $this->assertEquals([BuildStep::command('yarn install --frozen-lockfile --ignore-engines')], $yarn->install);
    }

    public function test_yarns_ignored_release_follows_corepack(): void
    {
        $commands = HostBuildCommands::of('HUSKY=0 LEFTHOOK=0 CI=1 '.JsPackageManager::ENSURE_COREPACK.' && corepack enable && YARN_IGNORE_PATH=1 yarn install --immutable', '');

        $this->assertTrue($commands->ignoreYarnPath);
        $this->assertEquals([BuildStep::command('yarn install --immutable')], $commands->install);
        $this->assertFalse(HostBuildCommands::of('YARN_IGNORE_PATH=1 yarn install', '')->ignoreYarnPath);
    }

    /** jsoncrack's recipe spells out the engine's own pnpm line. */
    public function test_a_recipe_spelling_the_engines_corepack_line_gets_the_same_options(): void
    {
        $commands = HostBuildCommands::of(JsPackageManager::ENSURE_COREPACK.' && corepack enable && corepack prepare pnpm@10.20.0 --activate && pnpm install --frozen-lockfile', '');

        $this->assertSame(['pnpm@10.20.0', false], [$commands->corepack, $commands->ciInstallEnv]);
        $this->assertEquals([BuildStep::command('pnpm install --frozen-lockfile')], $commands->install);
    }

    public function test_a_projects_own_line_is_its_command_as_written(): void
    {
        foreach (['corepack enable && pnpm install', 'npm install -g bun && bun install', 'HUSKY=0 npm ci', JsPackageManager::ENSURE_COREPACK.' && corepack enable && '] as $own) {
            $commands = HostBuildCommands::of($own, '');

            $this->assertSame(['', false, false], [$commands->corepack, $commands->ciInstallEnv, $commands->ignoreYarnPath], $own);
            $this->assertEquals([BuildStep::command($own)], $commands->install, $own);
        }
        $this->assertSame([], HostBuildCommands::of('  ', '')->install);
    }

    public function test_an_optional_command_is_a_step_that_may_fail(): void
    {
        $steps = HostBuildCommands::steps("npm run build && { { sh -c 'a && { b; }' || echo \"}\"; } || true; } && npm run docs");

        $this->assertEquals([
            BuildStep::command('npm run build'),
            BuildStep::command("sh -c 'a && { b; }' || echo \"}\"")->optional(),
            BuildStep::command('npm run docs'),
        ], $steps);
    }

    public function test_text_the_steps_would_not_write_again_stays_one_command(): void
    {
        foreach (['{ { a; } || true; } && ', '{ { a; } || true; }x', 'x && { { -a; } || true; }', '{ { a; } || true; } && -b'] as $text) {
            $this->assertEquals([BuildStep::command($text)], HostBuildCommands::steps($text), $text);
        }
    }

    public function test_an_engine_step_is_taken_only_where_the_engine_wrote_it_whole(): void
    {
        $step = BuildStep::go('app', '.', false, []);
        $engine = ['go build -o app .' => $step];

        $this->assertEquals([$step, BuildStep::command('./scripts/embed.sh')], HostBuildCommands::steps('go build -o app . && ./scripts/embed.sh', $engine));
        $this->assertEquals([$step->optional()], HostBuildCommands::steps('{ { go build -o app .; } || true; }', $engine));
        $this->assertEquals([BuildStep::command('CGO_ENABLED=0 go build -o app .')], HostBuildCommands::steps('CGO_ENABLED=0 go build -o app .', $engine));
        $this->assertEquals([BuildStep::command('go build -o app . -v')], HostBuildCommands::steps('go build -o app . -v', $engine));
    }

    public function test_the_go_build_is_the_step_the_engine_resolved(): void
    {
        $this->project(['go.mod' => "module example.com/tool\n", 'cmd/api/main.go' => "package main\n\nimport \"C\"\n\nfunc main() { println(1) }\n", 'cmd/worker/main.go' => "package main\n\nfunc main() { println(2) }\n"]);

        $this->assertEquals(
            [GoRuntime::buildCommand($this->dir) => BuildStep::go('app', './cmd/api', true, ['cmd/api', 'cmd/worker'])],
            GoRuntime::buildSteps($this->dir)
        );
    }

    public function test_the_rust_packages_and_the_locked_cargo_build_are_steps_the_broker_writes(): void
    {
        $this->project(['Cargo.toml' => "[package]\nname = \"app\"\n", 'Cargo.lock' => '']);

        $commands = HostBuildCommands::of(RustRuntime::systemPackages(), RustRuntime::buildCommand($this->dir), RustRuntime::buildSteps($this->dir));

        $this->assertEquals([BuildStep::rustPackages()], $commands->install);
        $this->assertEquals([BuildStep::cargoLocked()], $commands->build);
        unlink($this->dir.'/Cargo.lock');
        $this->assertEquals([BuildStep::command('cargo build --release')], HostBuildCommands::steps(RustRuntime::buildCommand($this->dir), RustRuntime::buildSteps($this->dir)));
    }

    public function test_the_gradle_wrapper_and_the_artifact_check_are_steps_and_the_images_gradle_a_command(): void
    {
        $this->project(['build.gradle' => '', 'gradlew' => "#!/bin/sh\n", 'gradle/wrapper/gradle-wrapper.jar' => 'x', 'gradle/wrapper/gradle-wrapper.properties' => '']);
        $build = JavaRuntime::gradleBuildCommand($this->dir).' && '.JavaRuntime::artifactCheckCommand();

        $this->assertEquals([BuildStep::gradleWrapper(), BuildStep::javaArtifact()], HostBuildCommands::steps($build, JavaRuntime::buildSteps($this->dir)));
        $this->assertEquals(
            [BuildStep::command('gradle --no-daemon assemble'), BuildStep::javaArtifact()],
            HostBuildCommands::steps('gradle --no-daemon assemble && '.JavaRuntime::artifactCheckCommand(), JavaRuntime::buildSteps(sys_get_temp_dir()))
        );
    }

    public function test_the_python_install_is_the_variant_the_engine_resolved(): void
    {
        $pyproject = "[project]\nname = \"a\"\n\n[dependency-groups]\ndev = [\"pytest\"]\nserver = [\"flask\"]\n";
        $files = ['uv.lock' => true, 'pyproject.toml' => true];

        $this->assertEquals(
            [BuildStep::python('uv', 'server')],
            HostBuildCommands::steps(PythonRuntime::installCommand($files, $pyproject), PythonRuntime::installSteps($files, $pyproject))
        );
        $this->assertEquals(
            [BuildStep::python('requirements')],
            HostBuildCommands::steps(PythonRuntime::installCommand(['requirements.txt' => true]), PythonRuntime::installSteps(['requirements.txt' => true]))
        );
    }

    /** @param  array<string, string>  $files */
    private function project(array $files): void
    {
        $this->dir = sys_get_temp_dir().'/host-build-commands-'.bin2hex(random_bytes(6));
        foreach ($files as $path => $content) {
            @mkdir(dirname($this->dir.'/'.$path), 0777, true);
            file_put_contents($this->dir.'/'.$path, $content);
        }
    }
}
