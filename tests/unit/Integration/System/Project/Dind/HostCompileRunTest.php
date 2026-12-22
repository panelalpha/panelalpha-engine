<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Dind\DindImageStore;
use App\Lib\Deploy\Engine\BuildMemory;
use App\Lib\Deploy\Engine\ContainerEngine;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Lib\Deploy\Engine\HostBuilder;
use App\Models\User;
use App\System;
use App\System\Filesystem as SystemFilesystem;
use App\System\Privileged;
use App\System\Project\Dind;
use App\System\Project\Dind\HostCompile;
use App\System\Project\Dind\InnerDocker;
use App\System\Project\Dind\ProjectFiles;
use App\System\Project\Dind\ShellOperations;
use Symfony\Component\Process\Process;
use Tests\Support\HostCommand;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * HostCompile::run() end to end with every host command recorded instead of run:
 * which recipes it compiles, the commands it issues in order, and what it refuses.
 */
class HostCompileRunTest extends TestCase
{
    private string $home = '';

    private string $username = '';

    private ?object $lastSystem = null;

    /** @var list<string> what the fake build writes, by absolute path */
    private array $buildWrites = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->username = 'hcrun' . bin2hex(random_bytes(3));
        $this->home = sys_get_temp_dir() . '/pa-hcrun-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/project', 0755, true);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->username);
        (new Process(['rm', '-rf', $this->home]))->run();
        parent::tearDown();
    }

    public function test_a_recipe_served_from_its_own_image_compiles_nothing(): void
    {
        file_put_contents($this->home . '/project/index.php', '<?php echo 1;');

        $system = $this->compile([]);

        $this->assertSame([], $system->calls);
    }

    public function test_a_vite_site_is_compiled_in_the_accounts_daemon_and_handed_to_the_account(): void
    {
        $this->viteProject(builds: true);

        $system = $this->compile([]);

        $dir = $this->home . '/project';
        $this->assertSame([
            ['exec', ['prepare-cache']],
            ['exec', Privileged::files()->handTreeToAccount($dir, 1001, 1001, false)],
            ['runProcess', [
                'node-build', $dir, 'node:22-bookworm-slim', 'HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund', 'npm run build',
                '{"HOST":"'.TestNetwork::ANY.'","HOSTNAME":"'.TestNetwork::ANY.'","PORT":"8080","HUSKY":"0","CI":"true"}', 'isolated', 'node', '',
            ]],
            ['exec', Privileged::files()->changeOwnerRecursively('1001:1001', $dir . '/dist')],
        ], $system->calls);
    }

    /** The last build's dist/ goes before this one runs, and a page it left is never what is served. */
    public function test_a_rebuild_in_place_removes_the_last_output_before_it_builds(): void
    {
        $this->viteProject(builds: false);
        $dir = $this->home . '/project';
        mkdir($dir . '/dist');
        file_put_contents($dir . '/dist/index.html', '<!doctype html>');

        $this->expectExceptionMessage('Static build finished but dist/index.html is missing');

        try {
            $this->compile([]);
        } finally {
            $this->assertSame(['exec', Privileged::files()->removeTree($dir . '/dist')], $this->lastSystem->calls[2] ?? null);
            $this->assertSame('runProcess', $this->lastSystem->calls[3][0] ?? null);
        }
    }

    /** `next start` ran as root and wrote its route cache into .next; the rebuild could not unlink it and fell back. */
    public function test_a_next_rebuild_gets_its_tree_back_and_starts_without_the_last_build_but_its_cache(): void
    {
        $dir = $this->home . '/project';
        file_put_contents($dir . '/package.json', '{"name":"web","scripts":{"build":"next build","start":"next start"},"dependencies":{"next":"^16.0.0","react":"^19.0.0","react-dom":"^19.0.0"}}');
        file_put_contents($dir . '/package-lock.json', '{}');
        mkdir($dir . '/node_modules');
        foreach (['.next/server/route-cache/APP_PAGE/228f/r1.html', '.next/cache/webpack/x.pack', '.next/BUILD_ID'] as $file) {
            @mkdir(dirname($dir . '/' . $file), 0777, true);
            file_put_contents($dir . '/' . $file, 'old');
        }
        $this->buildWrites = [$dir . '/.next/BUILD_ID'];

        $calls = $this->compile([])->calls;

        $this->assertSame(['exec', Privileged::files()->handTreeToAccount($dir, 1001, 1001, false)], $calls[1]);
        $this->assertSame('files.removeTree', $calls[2][1][1] ?? null);
        $this->assertEqualsCanonicalizing([$dir . '/.next/BUILD_ID', $dir . '/.next/server'], array_slice($calls[2][1], 3));
        $this->assertSame('node-build', $calls[3][1][0] ?? null, json_encode($calls));
    }

    public function test_without_a_build_cache_node_modules_is_not_isolated(): void
    {
        $this->viteProject(builds: true);

        $system = $this->compile(['cacheFails' => true]);

        $this->assertSame('shared', $system->calls[2][1][6] ?? null, json_encode($system->calls));
        $this->assertCount(4, $system->calls);
    }

    /** An account container made before the project cache existed does not mount it, so the build goes without. */
    public function test_an_account_that_does_not_mount_the_cache_builds_without_it(): void
    {
        $this->viteProject(builds: true);

        $system = $this->compile(['noCacheMount' => true]);

        $this->assertNotContains(['exec', ['prepare-cache']], $system->calls);
        $this->assertSame('shared', $system->calls[1][1][6] ?? null, json_encode($system->calls));
    }

    public function test_a_host_run_node_app_ships_its_node_modules(): void
    {
        $dir = $this->home . '/project';
        file_put_contents($dir . '/package.json', '{"name":"api","scripts":{"start":"node server.js"},"dependencies":{"express":"^4.19.0"}}');
        file_put_contents($dir . '/package-lock.json', '{}');
        file_put_contents($dir . '/server.js', 'require("express")().listen(3000);');
        mkdir($dir . '/node_modules');

        $system = $this->compile([]);

        $this->assertSame([
            ['exec', ['prepare-cache']],
            ['exec', Privileged::files()->handTreeToAccount($dir, 1001, 1001, false)],
            ['runProcess', [
                'node-build', $dir, 'node:22-bookworm-slim', 'HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund', '',
                '{"HOST":"'.TestNetwork::ANY.'","HOSTNAME":"'.TestNetwork::ANY.'","PORT":"3000","HUSKY":"0","CI":"true"}', 'shared', 'node', '',
            ]],
            ['exec', Privileged::files()->changeOwnerRecursively('1001:1001', $dir . '/node_modules')],
        ], $system->calls);
    }

    public function test_a_host_run_app_without_node_modules_fails(): void
    {
        $dir = $this->home . '/project';
        file_put_contents($dir . '/package.json', '{"name":"api","scripts":{"start":"node server.js"},"dependencies":{"express":"^4.19.0"}}');
        file_put_contents($dir . '/package-lock.json', '{}');
        file_put_contents($dir . '/server.js', 'require("express")().listen(3000);');

        $this->expectExceptionMessage('Install finished but node_modules is missing');

        $this->compile([]);
    }

    public function test_a_build_that_leaves_no_index_fails_by_name(): void
    {
        $this->viteProject(builds: false);

        $this->expectExceptionMessage('Static build finished but dist/index.html is missing');

        $this->compile([]);
    }

    /**
     * The failure line is what Monitoring groups installs by, so it stays one sentence; what the build did
     * write goes to the deploy log, and an esbuild/tailwind project's page is in the checkout, not in dist/.
     */
    public function test_a_build_that_leaves_no_index_says_what_it_wrote(): void
    {
        $this->viteProject(builds: false);
        $this->buildWrites = [$this->home . '/project/dist/main.js'];
        $logger = DeployLogger::start($this->username);
        $logger->stage(DeployLogger::STAGE_RUNNING);

        try {
            $this->compile(['streamBuild' => true]);
            $this->fail('the deploy was expected to fail on the missing index.html');
        } catch (\Exception $e) {
            $this->assertSame('Static build finished but dist/index.html is missing', $e->getMessage());
        }
        $logger->finish(DeployLogger::STATUS_FAILED, 'done');

        $this->assertContains(
            'The build wrote dist/main.js, but no index.html. '
            .'The project keeps its own index.html in the project root, not in dist/. '
            .'Nothing in dist/ can be served as a static site: build the page\'s index.html into dist/, '
            .'or deploy the project with a strategy that runs its own server.',
            array_column($logger->read()['lines'], 'msg')
        );
    }

    /**
     * An Astro repository with a stub root astro.config and the site in a nested package no workspace declaration
     * names (an Nx layout): the report names where the pages are instead of claiming the project has no page at all.
     */
    public function test_an_astro_build_whose_root_config_has_no_pages_names_the_nested_site(): void
    {
        $dir = $this->home . '/project';
        file_put_contents($dir . '/package.json', '{"name":"ddd-toolbox","private":true,"scripts":{"postinstall":"cd apps/ddd-toolbox && pnpm install"},"dependencies":{"astro":"5.14.1"}}');
        file_put_contents($dir . '/pnpm-lock.yaml', "lockfileVersion: '9.0'\n");
        file_put_contents($dir . '/astro.config.mjs', "export default defineConfig({});\n");
        mkdir($dir . '/apps/ddd-toolbox/src/pages', 0777, true);
        file_put_contents($dir . '/apps/ddd-toolbox/package.json', '{"name":"ddd-toolbox-app","scripts":{"build":"astro build"},"dependencies":{"astro":"5.7.4"}}');
        file_put_contents($dir . '/apps/ddd-toolbox/astro.config.mjs', "export default defineConfig({});\n");
        file_put_contents($dir . '/apps/ddd-toolbox/src/pages/index.astro', "<h1>hi</h1>\n");
        $logger = DeployLogger::start($this->username);
        $logger->stage(DeployLogger::STAGE_RUNNING);

        try {
            $this->compile(['streamBuild' => true]);
            $this->fail('the deploy was expected to fail on the missing index.html');
        } catch (\Exception $e) {
            $this->assertSame('Static build finished but dist/index.html is missing', $e->getMessage());
        }
        $logger->finish(DeployLogger::STATUS_FAILED, 'done');

        $this->assertContains(
            'The build created no dist/. The astro.config at the repository root has no src/pages, so Astro built 0 pages. '
            .'The Astro site is in apps/ddd-toolbox/ (its own astro.config and src/pages), which this build does not run: '
            .'build that folder, or move the site to the repository root.',
            array_column($logger->read()['lines'], 'msg')
        );
    }

    /** Detection already sets YARN_IGNORE_PATH for the app; the host build still says why it runs another Yarn. */
    public function test_a_yarn_path_outside_the_checkout_is_ignored_and_named_once(): void
    {
        $dir = $this->home . '/project';
        $this->viteProject(builds: true);
        unlink($dir . '/package-lock.json');
        file_put_contents($dir . '/yarn.lock', "# yarn lockfile v1\n");
        file_put_contents($dir . '/.yarnrc', "yarn-path \"../oppia_tools/yarn-1.22.15/bin/yarn\"\n");
        $logger = DeployLogger::start($this->username);
        $logger->stage(DeployLogger::STAGE_RUNNING);

        $this->compile(['streamBuild' => true]);
        $logger->finish(DeployLogger::STATUS_SUCCESS, 'done');

        $named = array_filter(
            array_column($logger->read()['lines'], 'msg'),
            static fn (string $line): bool => str_starts_with($line, 'Running the build image\'s Yarn instead of the one .yarnrc names')
        );
        $this->assertCount(1, $named);
    }

    public function test_a_failed_compile_reports_the_build_output(): void
    {
        $this->viteProject(builds: true);

        $this->expectExceptionMessage('vite: not found');

        $this->compile(['exit' => 127, 'stderr' => 'sh: 1: vite: not found']);
    }

    /** A Vite site whose build writes dist/index.html when $builds. */
    private function viteProject(bool $builds): void
    {
        $dir = $this->home . '/project';
        file_put_contents($dir . '/package.json', '{"name":"site","private":true,"scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');
        file_put_contents($dir . '/package-lock.json', '{}');
        file_put_contents($dir . '/index.html', '<!doctype html><title>x</title>');
        $this->buildWrites = $builds ? [$dir . '/dist/index.html'] : [];
    }

    /** @param array{exit?: int, stderr?: string, cacheFails?: bool, streamBuild?: bool} $build */
    private function compile(array $build): object
    {
        $build['writes'] = $this->buildWrites;
        $system = new class ($build) extends System {
            /** @var list<array{0: string, 1: list<string>}> */
            public array $calls = [];

            /** @param array{exit?: int, stderr?: string, cacheFails?: bool, writes: list<string>, streamBuild?: bool} $build */
            public function __construct(private array $build)
            {
            }

            public function filesystem(): SystemFilesystem
            {
                return new class ($this) extends SystemFilesystem {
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

                    public function ls(string $path): array
                    {
                        return is_dir($path) ? (scandir($path) ?: []) : [];
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->calls[] = ['exec', (array) $cmd];
                if ((array) $cmd === ['prepare-cache'] && ($this->build['cacheFails'] ?? false)) {
                    throw new \RuntimeException('cache dir not writable');
                }

                return '';
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);
                $this->calls[] = ['execOnHost', (array) $cmd];

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->calls[] = ['runProcess', (array) $cmd];
                foreach ($this->build['writes'] as $path) {
                    @mkdir(dirname($path), 0777, true);
                    file_put_contents($path, '<!doctype html>');
                }
                $process = new Process([
                    'php', '-r', 'fwrite(STDERR, ' . var_export($this->build['stderr'] ?? '', true) . '); exit(' . ($this->build['exit'] ?? 0) . ');',
                ]);
                $process->run();

                return $process;
            }
        };

        $model = new User();
        $model->username = $this->username;
        $model->details = ['UID' => 1001, 'GID' => 1001];

        $builder = $this->createStub(HostBuilder::class);
        $builder->method('prepareCacheArgv')->willReturn(['prepare-cache']);
        // A final class, so the stub cannot make one up when a test opens a deploy log.
        $builder->method('memoryOrigin')->willReturn(new BuildMemory('8192'));
        $flags = $build;
        $builder->method('nodeBuildArgv')->willReturnCallback(
            static fn (EngineAccount $account, string $image, string $install, string $build, array $env = [], bool $isolate = true, bool $isNode = true, string $appRoot = ''): array => ($flags['streamBuild'] ?? false)
                // An open deploy log streams the build for real; this argv is what the test's host can run.
                ? ['sh', '-c', 'for f; do mkdir -p "${f%/*}" && : > "$f"; done', 'sh', ...$flags['writes']]
                : [
                    'node-build', $account->projectDir(), $image, $install, $build, json_encode($env), $isolate ? 'isolated' : 'shared', $isNode ? 'node' : 'plain', $appRoot,
                ]
        );
        $engine = $this->createStub(ContainerEngine::class);
        $engine->method('hostBuilder')->willReturn($builder);

        $inner = $this->createStub(InnerDocker::class);
        $inner->method('imageStore')->willReturn(new DindImageStore());

        $dind = $this->createStub(Dind::class);
        $dind->method('username')->willReturn($this->username);
        $dind->method('userModel')->willReturn($model);
        $dind->method('system')->willReturn($system);
        $dind->method('userAppDirPath')->willReturn($this->home . '/project');
        $dind->method('engine')->willReturn($engine);
        $dind->method('engineAccount')->willReturn(new EngineAccount($this->username, $this->home, '1001:1001'));
        $dind->method('innerDocker')->willReturn($inner);
        $dind->method('accountMountsProjectCache')->willReturn(! ($build['noCacheMount'] ?? false));
        $dind->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('projectTree')->willReturnCallback(fn (): ProjectFiles => new ProjectFiles($dind));

        $this->lastSystem = $system;
        (new HostCompile($dind))->run();

        return $system;
    }
}
