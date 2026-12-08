<?php

namespace Tests\Integration\System\Project\Dind;

use App\Exceptions\DeployCancelledException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Dind\DindImageStore;
use App\Lib\Deploy\Engine\BuildMemory;
use App\Lib\Deploy\Engine\ContainerEngine;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Engine\HostBuilder;
use App\Lib\Deploy\Plan\DeployOutcome;
use App\Lib\Deploy\Plan\PlanCorrection;
use App\Lib\Deploy\Plan\PlanCorrections;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\Runtime\GoRuntime;
use App\Lib\Deploy\Platform\Runtime\HostNodeBuild;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Runtime\RustRuntimeLibraries;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Models\User;
use App\System;
use App\System\Filesystem as SystemFilesystem;
use App\System\Privileged;
use App\System\Privileged\BuildCommands;
use App\System\Project\Dind;
use App\System\Project\Dind\ComposeWriter;
use App\System\Project\Dind\HostCompile;
use App\System\Project\Dind\InnerDocker;
use App\System\Project\Dind\ProjectFiles;
use App\System\Project\Dind\ShellOperations;
use Symfony\Component\Process\Process;
use Tests\Support\BuildCommandsText;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * HostCompile::run() where a compile does not go as planned: a bun compile retried on Node, a base image
 * the host cannot refresh, a Go program's embedded frontend, a Rust binary missing libraries at runtime, and a
 * site generator that builds in its own image rather than Node's.
 */
class HostCompileFallbacksTest extends TestCase
{
    private const NODE = 'node:22-bookworm-slim';

    private const JEKYLL_AT_ROOT = 'printf \'url: ""\\nbaseurl: ""\\n\' > /tmp/panelalpha-jekyll.yml';

    private const JEKYLL_CONFIG = '--config "$(ls _config.yml _config.yaml _config.toml 2>/dev/null | head -n1)",/tmp/panelalpha-jekyll.yml';

    private string $home = '';

    private string $username = '';

    private ?DeployLogger $deploy = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['deploy.step_idle_timeout' => 0]);
        $this->username = 'hcfb'.bin2hex(random_bytes(3));
        $this->home = sys_get_temp_dir().'/pa-hcfb-'.bin2hex(random_bytes(4));
        mkdir($this->home.'/project', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->deploy = null;
        gc_collect_cycles();
        DeployLogger::deleteUserLogs($this->username);
        (new Process(['rm', '-rf', $this->home]))->run();
        parent::tearDown();
    }

    public function test_a_failed_bun_compile_is_retried_on_node_with_the_node_commands(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['bun.lockb' => '']);
        $install = 'HUSKY=0 LEFTHOOK=0 CI=1 bun install';

        $system = $this->compile([
            'exits' => [[1, 'bun: illegal instruction'], [0, '']],
            'onBuild' => fn (int $n) => $n === 2 ? $this->write('dist/index.html', '<!doctype html>') : null,
        ]);

        $this->assertSame([HostNodeBuild::BUN_IMAGE, self::NODE], array_column($system->builds, 2));
        $this->assertSame([HostNodeBuild::bunInstallCommand($install), HostNodeBuild::bunBuildCommand('bun run build')], array_slice($system->builds[0], 3, 2));
        $this->assertSame([HostNodeBuild::nodeInstallCommand($install), HostNodeBuild::nodeBuildCommand('bun run build')], array_slice($system->builds[1], 3, 2));
        $this->assertContains('Bun compile failed, retrying with Node: bun: illegal instruction', $this->lines());
    }

    public function test_a_bun_project_installed_with_npm_on_the_node_retry_corrects_its_planned_package_manager(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['bun.lockb' => '']);
        $outcome = DeployOutcome::of($this->deploy);
        $outcome?->prepared(DetectProjectStrategy::detect($this->home.'/project'), $this->home.'/project', null);

        $this->compile([
            'exits' => [[1, 'bun: illegal instruction'], [0, '']],
            'onBuild' => fn (int $n) => $n === 2 ? $this->write('dist/index.html', '<!doctype html>') : null,
        ]);

        $recorded = $outcome?->read();
        $this->assertNotNull($recorded);
        $this->assertSame(
            [['kind' => 'package_manager', 'planned' => 'bun', 'actual' => 'npm']],
            array_map(static fn (PlanCorrection $c): array => $c->toArray(), PlanCorrections::between($recorded['planned'], $recorded['actual']))
        );
    }

    public function test_the_folder_netlify_toml_publishes_is_cleaned_before_the_build_but_a_settings_folder_git_tracks_is_kept(): void
    {
        $this->siteProject(['package-lock.json' => '{}', 'netlify.toml' => "[build]\npublish = \"site\"\n", 'site/stale.html' => 'old', 'public/robots.txt' => '']);

        $system = $this->compile([
            'details' => [ServeOverride::OUTPUT_KEY => 'public'],
            'onExec' => static fn (array $argv): string => match (true) {
                str_contains(implode(' ', $argv), "'rev-parse'") => "true\n",
                str_contains(implode(' ', $argv), "'ls-files'") => str_contains(implode(' ', $argv), "'public'") ? "public/robots.txt\n" : '',
                default => '',
            },
            'onBuild' => fn () => $this->write('public/index.html', '<!doctype html>'),
        ]);

        $removed = array_merge(...array_map(
            static fn (array $argv): array => array_slice($argv, (int) array_search('--', $argv, true) + 1),
            array_values(array_filter($system->execs, static fn (array $argv): bool => in_array('files.removeTree', $argv, true)))
        ));
        $this->assertContains($this->home.'/project/site', $removed);
        $this->assertNotContains($this->home.'/project/public', $removed);
    }

    /**
     * The retry installs afresh, without the project's bun lockfile: npm's peer refusal there says nothing about the
     * project, and reporting it hid the bun attempt's own failure (a `prepare` script needing go or npm) behind
     * "the project's dependencies conflict with each other".
     */
    public function test_a_node_retry_that_fails_to_install_leaves_the_bun_attempts_failure(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['bun.lockb' => '']);
        $bun = "19 |   const result = spawnSync(command, args, {\nerror: go mod vendor exited null\n"
            ."at run (/app/scripts/prepare.ts:24:15)\nerror: prepare script from \"site\" exited with 1";
        $npm = "npm error code ERESOLVE\nnpm error ERESOLVE could not resolve\nnpm error\n"
            ."npm error While resolving: site@1.0.0\nnpm error Found: react@18.2.0";

        try {
            $this->compile(['exits' => [[1, $bun], [1, $npm]]]);
            $this->fail('a retry that fails too must fail the compile');
        } catch (\Exception $e) {
            $this->assertSame($bun, $e->getMessage());
        }

        $this->assertContains('The Node retry failed too: '.$npm, $this->lines());
    }

    /** A retry that did install and then failed on its own build is the one to report: it got past what the bun attempt could not. */
    public function test_a_node_retry_that_builds_after_installing_reports_its_own_failure(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['bun.lockb' => '']);
        $bun = "error: illegal instruction";
        $npm = "npm error Missing script: \"build\"";

        try {
            $this->compile(['exits' => [[1, $bun], [1, $npm, HostNodeBuild::INSTALLED_MARKER."\n"]]]);
            $this->fail('the failed retry build must surface');
        } catch (\Exception $e) {
            $this->assertSame($npm, $e->getMessage());
        }

        $this->assertNotContains('The Node retry failed too: '.$npm, $this->lines());
    }

    public function test_a_cancel_during_the_node_retry_stops_the_compile(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['bun.lockb' => '']);

        try {
            $this->compile([
                'exits' => [[1, 'bun: illegal instruction']],
                'onBuild' => fn (int $n) => $n === 2 ? DeployLogger::requestCancel($this->username) : null,
            ]);
            $this->fail('the cancel must stop the compile');
        } catch (DeployCancelledException) {
        }

        $this->assertCount(0, array_filter($this->lines(), static fn (string $line): bool => str_starts_with($line, 'The Node retry failed too:')));
    }

    public function test_a_failed_node_compile_is_not_retried(): void
    {
        $this->siteProject(['package-lock.json' => '{}']);

        try {
            $this->compile(['exits' => [[1, 'vite: not found']]]);
            $this->fail('the failed compile must surface');
        } catch (\Exception $e) {
            $this->assertSame('vite: not found', $e->getMessage());
        }
    }

    public function test_a_lockfile_the_frozen_install_refuses_is_installed_from_package_json(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['package-lock.json' => '{}']);

        $system = $this->compile([
            'exits' => [[1, 'npm error `npm ci` can only install packages when your package.json and package-lock.json are in sync.'], [0, '']],
            'onBuild' => fn (int $n) => $n === 2 ? $this->write('dist/index.html', '<!doctype html>') : null,
        ]);

        $this->assertCount(2, $system->builds);
        $this->assertStringContainsString('npm install', $system->builds[1][3]);
    }

    /** A build script's own `npm ci` in a subdirectory refused its lockfile: unfreezing the project's install changes nothing. */
    public function test_a_lockfile_refusal_after_the_install_finished_is_not_retried(): void
    {
        $this->siteProject(['package-lock.json' => '{}']);
        $refusal = 'npm error `npm ci` can only install packages when your package.json and package-lock.json are in sync.';

        try {
            $this->compile(['exits' => [[1, $refusal, HostNodeBuild::INSTALLED_MARKER."\n"]]]);
            $this->fail('the failed build must surface');
        } catch (\Exception $e) {
            $this->assertSame($refusal, $e->getMessage());
        }
    }

    public function test_a_base_image_the_host_cannot_refresh_is_built_with_the_copy_it_has(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['package-lock.json' => '{}']);

        $system = $this->compile(['failingExec' => [Privileged::host()->refreshPublicImage(self::NODE)], 'onBuild' => $this->writesThePage(...)]);

        $this->assertSame([self::NODE], array_column($system->builds, 2));
        $this->assertContains('Could not refresh base image '.self::NODE.' on the host; building with the copy it has: pull refused', $this->lines());
        $this->assertContains('Static assets compiled', $this->lines());
    }

    public function test_a_webpack_4_build_runs_with_the_openssl_legacy_provider(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->siteProject(['package-lock.json' => '{}'], ['webpack' => '^4.46.0']);

        $system = $this->compile(['onBuild' => $this->writesThePage(...)]);

        $this->assertSame(NodeRuntime::LEGACY_OPENSSL_ENV.' && npm run build', $system->builds[0][4]);
        $this->assertContains('Webpack 4 build: enabling the OpenSSL legacy provider', $this->lines());
    }

    public function test_a_checkout_outside_the_account_project_directory_is_refused(): void
    {
        $this->siteProject(['package-lock.json' => '{}']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Refusing host build outside the account project directory');

        $this->compile(['accountHome' => $this->home.'/elsewhere']);
    }

    public function test_an_account_without_linux_ids_is_given_nothing(): void
    {
        $this->siteProject(['package-lock.json' => '{}']);

        $system = $this->compile(['ids' => false, 'onBuild' => $this->writesThePage(...)]);

        $this->assertCount(1, $system->builds);
        $this->assertNotContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/dist'), $system->execs);
    }

    public function test_a_go_program_whose_embedded_frontend_fails_to_build_is_compiled_without_it(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->goProject();

        $system = $this->compile(['exits' => [[1, 'vite: not found'], [0, '']]]);

        $this->assertSame([self::NODE, 'golang:1.22-alpine'], array_column($system->builds, 2));
        $this->assertSame(['node', 'plain'], array_column($system->builds, 7));
        $this->assertSame('web', $system->builds[0][8]);
        $this->assertContains('Building the frontend in web/ first: main.go: web/dist is embedded by the Go build and is not in the checkout', $this->lines());
        $this->assertContains('The frontend build in web/ failed; compiling Go without it: vite: not found', $this->lines());
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/.'), $system->execs);
    }

    public function test_a_cancel_during_a_go_programs_frontend_build_stops_the_compile(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->goProject();

        try {
            $this->compile(['onBuild' => fn () => DeployLogger::requestCancel($this->username)]);
            $this->fail('the cancel must stop the compile');
        } catch (DeployCancelledException) {
        }

        $this->assertCount(0, array_filter($this->lines(), static fn (string $line): bool => str_contains($line, 'compiling Go without it')));
    }

    public function test_a_rust_binary_missing_libraries_in_its_runtime_image_has_them_bundled(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->rustProject();
        $this->write(RustRuntimeLibraries::MISSING_FILE, "libpq.so.5\n");

        $system = $this->compile([]);

        $images = array_column($system->builds, 2);
        $this->assertCount(4, $images);
        $this->assertSame([$images[0], 'rust:1-slim-bookworm', $images[0], 'rust:1-slim-bookworm'], $images);
        $this->assertSame(
            [RustRuntimeLibraries::CHECK, RustRuntimeLibraries::BUNDLE, RustRuntimeLibraries::VERIFY],
            array_column(array_slice($system->builds, 1), 3),
        );
        $this->assertContains("Bundling the libraries rust:1-slim-bookworm lacks from {$images[0]} into ".RustRuntimeLibraries::DIR, $this->lines());
    }

    public function test_a_cancel_while_the_rust_binary_is_checked_is_not_taken_for_a_failed_check(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->rustProject();

        try {
            $this->compile(['onBuild' => fn (int $n) => $n === 2 ? DeployLogger::requestCancel($this->username) : null]);
            $this->fail('the cancel must stop the compile');
        } catch (DeployCancelledException) {
        }

        $this->assertCount(0, array_filter($this->lines(), static fn (string $line): bool => str_starts_with($line, 'Could not check the Rust binary')));
    }

    public function test_a_static_site_given_a_build_stage_is_checked_for_its_index_at_the_root(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->write('index.html', '<!doctype html>');
        app(DeployPlanContext::class)->set(DeployPlan::fromArray(['build' => [['run' => 'npx tailwindcss -o style.css']]]));

        $system = $this->compile([]);

        $this->assertSame('npx tailwindcss -o style.css', $system->builds[0][4] ?? null);
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/.'), $system->execs);
        $this->assertContains('Static assets compiled', $this->lines());
    }

    /** Astro runs mounted when it is a server; its static recipe is served by nginx, so its page is checked for. */
    public function test_a_static_astro_build_without_its_page_fails_rather_than_serving_an_empty_directory(): void
    {
        $this->astroProject("export default {};\n");

        $this->expectExceptionMessage('Static build finished but dist/index.html is missing');

        $this->compile([]);
    }

    public function test_a_static_astro_page_written_where_ssr_was_predicted_is_served_from_there(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->astroProject("export default { adapter: node({ mode: 'standalone' }), output: 'static' };\n");

        $this->compile(['onBuild' => fn (): mixed => $this->write('dist/index.html', '<!doctype html>')]);

        $this->assertContains('Serving dist/ as a static site: the build wrote dist/index.html', $this->lines());
        $this->assertContains('Static assets compiled', $this->lines());
    }

    public function test_a_nitro_build_that_wrote_no_server_entry_fails(): void
    {
        $this->nuxtProject();
        $execs = [];

        try {
            $this->compile(['onExec' => static function (array $argv) use (&$execs): string {
                $execs[] = $argv;

                return '';
            }]);
            $this->fail('a build that leaves no server entry must fail');
        } catch (\Exception $e) {
            $this->assertSame(StandaloneNodeServe::missingEntryMessage(), $e->getMessage());
        }

        $this->assertContains(StandaloneNodeServe::nestedEntriesArgv($this->home.'/project'), $execs);
    }

    public function test_a_nitro_build_whose_nested_outputs_cannot_be_listed_has_no_entry(): void
    {
        $this->nuxtProject();
        $listing = StandaloneNodeServe::nestedEntriesArgv($this->home.'/project');

        $this->expectExceptionMessage(StandaloneNodeServe::missingEntryMessage());

        $this->compile(['onExec' => static function (array $argv) use ($listing): string {
            if ($argv === $listing) {
                throw new \RuntimeException('find: permission denied');
            }

            return '';
        }]);
    }

    public function test_a_workspace_apps_nitro_output_is_served_where_it_was_built(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->nuxtProject();
        $root = $this->home.'/project';
        $listing = StandaloneNodeServe::nestedEntriesArgv($root);

        $system = $this->compile(['onExec' => function (array $argv) use ($listing, $root): string {
            if ($argv !== $listing) {
                return '';
            }
            $this->write('apps/web/.output/server/index.mjs', 'export {}');

            return $root."/apps/web/.output/server/index.mjs\n";
        }]);

        $this->assertNotContains(Privileged::files()->rename($root.'/apps/web/.output', $root.'/.output'), $system->execs);
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $root.'/apps/web/.output'), $system->execs);
        $this->assertContains('Running node panelalpha.serve.mjs: the build wrote apps/web/.output/server/index.mjs, a Nitro server', $this->lines());
        $this->assertContains('Application compiled', $this->lines());
    }

    public function test_a_java_release_the_jdk_refuses_is_compiled_again_and_run_on_a_newer_jdk(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->write('pom.xml', '<project><modelVersion>4.0.0</modelVersion><groupId>a</groupId><artifactId>app</artifactId><version>1</version>'
            .'<properties><maven.compiler.release>21</maven.compiler.release></properties></project>');
        $writer = $this->createMock(ComposeWriter::class);
        $writer->expects($this->once())->method('replaceAppImage')->with('maven:3.9-eclipse-temurin-21', 'maven:3.9-eclipse-temurin-25', '1001:1001');

        $system = $this->compile([
            'exits' => [[1, 'Fatal error compiling: error: release version 25 not supported -> [Help 1]'], [0, '']],
            'composeWriter' => $writer,
        ]);

        $this->assertSame(['maven:3.9-eclipse-temurin-21', 'maven:3.9-eclipse-temurin-25'], array_column($system->builds, 2));
        $this->assertContains('The build refused the JDK in maven:3.9-eclipse-temurin-21; compiling again with'
            .' maven:3.9-eclipse-temurin-25, the JDK it asked for', $this->lines());
    }

    public function test_a_go_build_that_needs_cgo_is_compiled_again_and_run_on_the_debian_image(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('main.go', "package main\n\nimport _ \"github.com/bytecodealliance/wasmtime-go/v50\"\n\nfunc main() {}\n");
        $writer = $this->createMock(ComposeWriter::class);
        $writer->expects($this->once())->method('replaceAppImage')->with('golang:1.22-alpine', 'golang:1.22-bookworm', '1001:1001')->willReturn(true);

        $system = $this->compile([
            'exits' => [[1, "engine.go:12:2: undefined: Engine\n".GoRuntime::CGO_MARKER."github.com/bytecodealliance/wasmtime-go/v50"], [0, '']],
            'composeWriter' => $writer,
        ]);

        $this->assertSame(['golang:1.22-alpine', 'golang:1.22-bookworm'], array_column($system->builds, 2));
        $this->assertSame($system->builds[0][4], $system->builds[1][4]);
        $this->assertContains('The Go build needs cgo for github.com/bytecodealliance/wasmtime-go/v50 and golang:1.22-alpine has no C compiler;'
            .' compiling again in golang:1.22-bookworm, which the app then runs on', $this->lines());
    }

    public function test_a_go_build_failing_for_another_reason_is_not_compiled_again(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('main.go', "package main\n\nfunc main() { GetBuildTime() }\n");

        try {
            $this->compile(['exits' => [[1, 'main.go:3:15: undefined: GetBuildTime']]]);
            $this->fail('the compile must fail');
        } catch (\Exception $e) {
            $this->assertSame('main.go:3:15: undefined: GetBuildTime', $e->getMessage());
        }
    }

    public function test_a_php_project_without_a_package_json_has_no_frontend_to_build(): void
    {
        $this->write('composer.json', '{"require":{"php":"^8.3"}}');

        $system = $this->compile(['call' => fn (HostCompile $compile): bool => $compile->runForPhp($this->home.'/project', ['composer.json' => true])]);

        $this->assertFalse($system->result);
        $this->assertSame([], $system->builds);
    }

    public function test_a_php_frontend_whose_composer_install_fails_stops_there(): void
    {
        $this->write('composer.json', '{"require":{"php":"^8.3"}}');
        $this->write('package.json', '{"name":"theme","scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');

        try {
            $this->compile([
                'exits' => [[1, '']],
                'call' => fn (HostCompile $compile): bool => $compile->runForPhp($this->home.'/project', ['composer.json' => true, 'package.json' => true]),
            ]);
            $this->fail('the failed Composer install must surface');
        } catch (\Exception $e) {
            $this->assertSame('Host Composer install failed', $e->getMessage());
        }
    }

    public function test_a_php_frontend_whose_bun_build_fails_is_retried_on_node(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->write('package.json', '{"name":"theme","scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');
        $this->write('bun.lockb', '');

        $system = $this->compile([
            'exits' => [[1, 'bun: crashed'], [0, '']],
            'call' => fn (HostCompile $compile): bool => $compile->runForPhp($this->home.'/project', ['package.json' => true, 'bun.lockb' => true]),
        ]);

        $this->assertTrue($system->result);
        $this->assertSame([HostNodeBuild::BUN_IMAGE, self::NODE], array_column($system->builds, 2));
        $this->assertContains('Bun compile failed, retrying with Node: bun: crashed', $this->lines());
    }

    public function test_a_failed_host_php_build_reports_its_output(): void
    {
        $this->write('composer.json', '{"require":{"php":"^8.3"}}');

        try {
            $this->compile([
                'exits' => [[1, 'Your requirements could not be resolved']],
                'call' => static fn (HostCompile $compile): mixed => $compile->runPhpBuild('php:8.3-cli', ['install_command' => 'composer install --no-dev'], '', true),
            ]);
            $this->fail('the failed PHP build must surface');
        } catch (\Exception $e) {
            $this->assertSame('Your requirements could not be resolved', $e->getMessage());
        }
    }

    /** hugoDocs: a Hugo module's go.mod with no Go program, which Go's recipe took and failed on `no Go files`. */
    public function test_a_hugo_site_is_built_in_hugos_image_past_its_entrypoint(): void
    {
        $this->deploy = DeployLogger::start($this->username);
        $this->write('hugo.toml', "baseURL = 'https://gohugo.io/'\n");
        $this->write('go.mod', "module github.com/gohugoio/hugoDocs\n\ngo 1.26.0\n");
        $this->write('content/_index.md', "# Hugo\n");

        $system = $this->compile(['onBuild' => fn (): mixed => $this->write('public/index.html', '<!doctype html>')]);

        $this->assertSame(['site-build', $this->home.'/project', 'ghcr.io/gohugoio/hugo:v0.170.1'], array_slice($system->builds[0], 0, 3));
        $this->assertSame(['', 'hugo --gc --minify --baseURL /'], array_slice($system->builds[0], 3, 2));
        $this->assertSame('/var/cache/pa-js/hugo', json_decode($system->builds[0][5], true)['HUGO_CACHEDIR'] ?? null);
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/public'), $system->execs);
        $this->assertContains('Static assets compiled', $this->lines());
    }

    public function test_a_hugo_build_without_its_page_fails_rather_than_serving_an_empty_directory(): void
    {
        $this->write('hugo.toml', "title = 'x'\n");

        $this->expectExceptionMessage('Static build finished but public/index.html is missing');

        $this->compile([]);
    }

    public function test_a_failed_hugo_build_is_reported_as_the_sites(): void
    {
        $this->write('theme.toml', "name = 'PaperMod'\n");

        $this->expectExceptionMessage('Unable to locate config file or config directory');

        $this->compile(['exits' => [[1, 'Error: Unable to locate config file or config directory.']]]);
    }

    /** poole/lanyon: no Gemfile, so it is built as GitHub Pages builds it, in Ruby rather than Node. */
    public function test_a_jekyll_site_without_a_gemfile_is_built_with_the_github_pages_gems(): void
    {
        $this->write('_config.yml', "title: Lanyon\nplugins:\n  - jekyll-paginate\n");
        $this->write('_layouts/default.html', '{{ content }}');
        $this->write('package.json', '{"name":"lanyon","scripts":{"build":"echo"}}');

        $system = $this->compile(['onBuild' => fn (): mixed => $this->write('_site/index.html', '<!doctype html>')]);

        $this->assertSame('ruby:3.3-bookworm', $system->builds[0][2]);
        $this->assertSame(
            ['gem install github-pages --no-document', self::JEKYLL_AT_ROOT.' && "$GEM_HOME/bin/jekyll" build '.self::JEKYLL_CONFIG],
            array_slice($system->builds[0], 3, 2)
        );
    }

    public function test_a_jekyll_site_with_a_gemfile_is_built_from_its_bundle(): void
    {
        $this->write('_config.yml', "title: Poole\n");
        $this->write('Gemfile', "source 'https://rubygems.org'\ngem 'jekyll'\n");

        $system = $this->compile(['onBuild' => fn (): mixed => $this->write('_site/index.html', '<!doctype html>')]);

        $this->assertSame(
            ['bundle install --jobs 4 --retry 3', self::JEKYLL_AT_ROOT.' && bundle exec jekyll build '.self::JEKYLL_CONFIG],
            array_slice($system->builds[0], 3, 2)
        );
        $this->assertSame('/var/cache/pa-js/bundle', json_decode($system->builds[0][5], true)['BUNDLE_PATH'] ?? null);
    }

    /** jekyll/jekyll: the gem at the root, its site in docs/, which is where it is built and what is handed to the account. */
    public function test_a_librarys_jekyll_site_is_built_in_its_own_folder(): void
    {
        $this->write('jekyll.gemspec', "Gem::Specification.new\n");
        $this->write('Gemfile', "source 'https://rubygems.org'\ngemspec\n");
        $this->write('lib/jekyll.rb', "module Jekyll; end\n");
        $this->write('docs/_config.yml', "title: Jekyll\n");
        $this->write('docs/_layouts/default.html', '{{ content }}');

        $system = $this->compile(['onBuild' => fn (): mixed => $this->write('docs/_site/index.html', '<!doctype html>')]);

        $this->assertSame(['site-build', 'ruby:3.3-bookworm'], [$system->builds[0][0], $system->builds[0][2]]);
        $this->assertSame('docs', $system->builds[0][6]);
        $this->assertSame('gem install github-pages --no-document', $system->builds[0][3]);
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/docs/_site'), $system->execs);
    }

    /** vitejs/vite: a workspace of packages whose VitePress site in docs/ installs and builds there. */
    public function test_a_librarys_node_built_site_is_installed_and_built_in_its_own_folder(): void
    {
        $this->write('package.json', '{"name":"monorepo","private":true,"workspaces":["packages/*"]}');
        $this->write('docs/package.json', '{"name":"docs","private":true,"devDependencies":{"vitepress":"^1.6.0"}}');
        $this->write('docs/.vitepress/config.ts', "export default {};\n");

        $system = $this->compile(['onBuild' => fn (): mixed => $this->write('docs/.vitepress/dist/index.html', '<!doctype html>')]);

        $this->assertSame(['node-build', 'npx vitepress build', 'docs'], [$system->builds[0][0], $system->builds[0][4], $system->builds[0][8]]);
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/docs/.vitepress/dist'), $system->execs);
    }

    /** vitejs/vite: docs/ without a lockfile of its own installs the pnpm workspace at the root, outside the per-folder node_modules cache. */
    public function test_a_workspace_members_site_is_installed_at_the_root_and_served_from_its_folder(): void
    {
        $this->write('package.json', '{"name":"monorepo","private":true}');
        $this->write('pnpm-workspace.yaml', "packages:\n  - 'packages/*'\n  - docs\n");
        $this->write('pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
        $this->write('docs/package.json', '{"name":"docs","private":true,"devDependencies":{"vitepress":"^1.6.0"}}');
        $this->write('docs/.vitepress/config.ts', "export default {};\n");

        $system = $this->compile(['onBuild' => fn (): mixed => $this->write('docs/.vitepress/dist/index.html', '<!doctype html>')]);

        $this->assertStringContainsString('pnpm install --frozen-lockfile', $system->builds[0][3]);
        $this->assertSame(["cd 'docs' && npx vitepress build", 'shared', ''], [$system->builds[0][4], $system->builds[0][6], $system->builds[0][8]]);
        $this->assertStringContainsString('"PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD":"1"', $system->builds[0][5]);
        $this->assertContains(Privileged::files()->changeOwnerRecursively('1001:1001', $this->home.'/project/docs/.vitepress/dist'), $system->execs);
    }

    private function astroProject(string $config): void
    {
        $this->write('package.json', '{"name":"site","private":true,"scripts":{"build":"astro build"},"dependencies":{"astro":"^5.0.0"}}');
        $this->write('package-lock.json', '{}');
        $this->write('astro.config.mjs', $config);
        mkdir($this->home.'/project/node_modules');
    }

    private function nuxtProject(): void
    {
        $this->write('package.json', '{"name":"n","private":true,"scripts":{"build":"nuxt build"},"dependencies":{"nuxt":"^3.12.0"}}');
        $this->write('package-lock.json', '{}');
        $this->write('nuxt.config.ts', "export default defineNuxtConfig({})\n");
        mkdir($this->home.'/project/node_modules');
    }

    private function writesThePage(): void
    {
        $this->write('dist/index.html', '<!doctype html>');
    }

    /**
     * @param  array<string, string>  $files
     * @param  array<string, string>  $devDependencies
     */
    private function siteProject(array $files, array $devDependencies = []): void
    {
        $this->write('package.json', (string) json_encode([
            'name' => 'site',
            'private' => true,
            'scripts' => ['build' => 'vite build'],
            'devDependencies' => ['vite' => '^5.0.0'] + $devDependencies,
        ]));
        $this->write('index.html', '<!doctype html><title>x</title>');
        foreach ($files as $path => $contents) {
            $this->write($path, $contents);
        }
    }

    private function goProject(): void
    {
        $this->write('go.mod', "module example.com/app\n\ngo 1.22\n");
        $this->write('main.go', "package main\n\nimport \"embed\"\n\n//go:embed web/dist\nvar dist embed.FS\n\nfunc main() {}\n");
        $this->write('web/package.json', '{"name":"web","scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');
    }

    private function rustProject(): void
    {
        $this->write('Cargo.toml', "[package]\nname = \"app\"\nversion = \"0.1.0\"\n\n[dependencies]\n");
        $this->write('src/main.rs', "fn main() {}\n");
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->home.'/project/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $contents);
    }

    /** @return list<string> */
    private function lines(): array
    {
        return array_map(static fn (array $line): string => (string) $line['msg'], $this->deploy?->entries() ?? []);
    }

    /**
     * @param  array{exits?: list<array{0: int, 1: string, 2?: string}>, onBuild?: callable(int): mixed, failingExec?: list<list<string>>, onExec?: callable(list<string>): mixed, accountHome?: string, ids?: bool, details?: array<string, mixed>, call?: callable(HostCompile): mixed, composeWriter?: ComposeWriter}  $behaviour
     */
    private function compile(array $behaviour): object
    {
        $system = new class($behaviour) extends System
        {
            /** @var list<list<string>> */
            public array $builds = [];

            /** @var list<list<string>> */
            public array $execs = [];

            public mixed $result = null;

            /** @param  array{exits?: list<array{0: int, 1: string, 2?: string}>, onBuild?: callable(int): mixed, failingExec?: list<list<string>>}  $behaviour */
            public function __construct(private array $behaviour) {}

            public function filesystem(): SystemFilesystem
            {
                return new class($this) extends SystemFilesystem
                {
                    public function fileExists(string $path): bool
                    {
                        return is_file($path);
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }

                    public function fileGetContents(string $path): string
                    {
                        return (string) @file_get_contents($path);
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->execs[] = (array) $cmd;
                if (in_array((array) $cmd, $this->behaviour['failingExec'] ?? [], true)) {
                    throw new \RuntimeException('pull refused');
                }
                if (isset($this->behaviour['onExec'])) {
                    return (string) ($this->behaviour['onExec'])((array) $cmd);
                }

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return $this->build((array) $cmd);
            }

            public function runProcessWithCallbacks(
                string|array $cmd,
                array $env = [],
                int $timeout = 600,
                ?callable $onStart = null,
                ?callable $onOutput = null,
                ?StepWatchdog $watchdog = null
            ): Process {
                return $this->build((array) $cmd);
            }

            /** @param  list<string>  $argv */
            private function build(array $argv): Process
            {
                if (LocalRoot::isRequest($argv)) {
                    $this->execs[] = $argv;

                    return FakeProcess::ok();
                }
                $this->builds[] = $argv;
                if (isset($this->behaviour['onBuild'])) {
                    ($this->behaviour['onBuild'])(count($this->builds));
                }
                [$code, $stderr, $stdout] = ($this->behaviour['exits'][count($this->builds) - 1] ?? [0, '']) + [2 => ''];

                return FakeProcess::of($code, $stdout, $stderr);
            }
        };

        $model = new User;
        $model->username = $this->username;
        $model->details = (($behaviour['ids'] ?? true) ? ['UID' => 1001, 'GID' => 1001] : []) + ($behaviour['details'] ?? []);

        $builder = $this->createStub(HostBuilder::class);
        $builder->method('prepareCacheArgv')->willReturn(['prepare-cache']);
        $builder->method('composerInstallArgv')->willReturn(['composer-install']);
        $builder->method('phpBuildArgv')->willReturnCallback(static fn (EngineAccount $account, string $image): array => ['php-build', $image]);
        $builder->method('memoryLimitMb')->willReturn(2048);
        $builder->method('memoryOrigin')->willReturn(new BuildMemory('2048m'));
        $builder->method('siteBuildArgv')->willReturnCallback(
            static fn (EngineAccount $account, string $image, BuildCommands $commands, array $env = [], string $appRoot = ''): array => [
                'site-build', $account->projectDir(), $image, BuildCommandsText::install($commands), BuildCommandsText::build($commands), (string) json_encode($env), $appRoot,
            ]
        );
        $builder->method('rustLibrariesArgv')->willReturnCallback(
            static fn (EngineAccount $account, string $image, string $step): array => ['rust-libraries', $account->projectDir(), $image, $step]
        );
        $builder->method('nodeBuildArgv')->willReturnCallback(
            static fn (EngineAccount $account, string $image, BuildCommands $commands, array $env = [], bool $isolate = true, bool $isNode = true, string $appRoot = ''): array => [
                'node-build', $account->projectDir(), $image, BuildCommandsText::install($commands), BuildCommandsText::build($commands), (string) json_encode($env), $isolate ? 'isolated' : 'shared', $isNode ? 'node' : 'plain', $appRoot,
            ]
        );
        $engine = $this->createStub(ContainerEngine::class);
        $engine->method('hostBuilder')->willReturn($builder);

        $inner = $this->createStub(InnerDocker::class);
        $inner->method('imageStore')->willReturn(new DindImageStore);

        $dind = $this->createStub(Dind::class);
        $dind->method('username')->willReturn($this->username);
        $dind->method('userModel')->willReturn($model);
        $dind->method('system')->willReturn($system);
        $dind->method('userAppDirPath')->willReturn($this->home.'/project');
        $dind->method('engine')->willReturn($engine);
        $dind->method('engineAccount')->willReturn(new EngineAccount($this->username, $behaviour['accountHome'] ?? $this->home, '1001:1001'));
        $dind->method('innerDocker')->willReturn($inner);
        $dind->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('projectTree')->willReturnCallback(fn (): ProjectFiles => new ProjectFiles($dind));
        if (isset($behaviour['composeWriter'])) {
            $dind->method('composeWriter')->willReturn($behaviour['composeWriter']);
        }

        $call = $behaviour['call'] ?? static fn (HostCompile $compile): mixed => $compile->run();
        $system->result = $call(new HostCompile($dind));

        return $system;
    }
}
