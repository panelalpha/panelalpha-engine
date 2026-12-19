<?php

namespace Tests\Integration\System\Project;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Dockerfile\BuildContextIgnore;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\Source\EngineArtifactExclude;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestableGitRepository;

/**
 * Engine Artifacts are listed in the checkout's local exclude file, against a
 * real git repository: `git status` stays clean and a forced pull keeps them.
 */
class DindEngineArtifactExcludeTest extends TestCase
{
    private string $tmpRoot;
    private string $homeRoot;
    private string $checkout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = str_replace('\\', '/', sys_get_temp_dir()) . '/pa-exclude-' . bin2hex(random_bytes(4));
        $this->homeRoot = $this->tmpRoot . '/home';
        $this->checkout = $this->homeRoot . '/alice/project';
        mkdir($this->checkout, 0777, true);
        AccountHomeRead::useHomesDir($this->homeRoot);
    }

    protected function tearDown(): void
    {
        AccountHomeRead::useHomesDir(null);
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_engine_artifacts_leave_git_status_clean_and_survive_a_forced_pull(): void
    {
        $this->gitInit();
        $this->put('composer.json', "{}\n");
        $this->put('.env.example', "APP_KEY=\n");
        $this->commitAll();

        $this->put('panelalpha.Dockerfile', "FROM php\n");
        $this->put('panelalpha-entrypoint.sh', "#!/bin/sh\n");
        $this->put('.env.default', "APP_KEY=\n");
        $this->put('.env', "APP_KEY=base64:kept\n");
        $this->put('.dockerignore', "node_modules\n");

        $this->exclude()->write();

        $this->assertSame('', $this->git('status', '--porcelain'));

        $this->git('reset', '--hard', 'HEAD');
        $this->git('clean', '-fd');

        $this->assertSame("APP_KEY=base64:kept\n", file_get_contents($this->checkout . '/.env'));
        $this->assertFileExists($this->checkout . '/panelalpha.Dockerfile');
    }

    public function test_a_generated_file_the_repository_tracks_is_not_listed(): void
    {
        $this->gitInit();
        $this->put('.env', "APP_KEY=committed\n");
        $this->put('.dockerignore', "vendor\n");
        $this->commitAll();

        $this->exclude()->write();

        $lines = explode("\n", $this->excludeFile('.git/info/exclude'));
        $this->assertNotContains('/.env', $lines);
        $this->assertNotContains('/.dockerignore', $lines);
        $this->assertContains('/panelalpha.Dockerfile', $lines);
    }

    public function test_the_engines_dockerfile_ignore_is_excluded_and_a_projects_is_not(): void
    {
        $this->gitInit();
        $this->put('Dockerfile', "FROM nginx\n");
        $this->put('api.Dockerfile.dockerignore', "secrets\n");
        $this->commitAll();

        $this->put('Dockerfile.dockerignore', BuildContextIgnore::render(null, 'Dockerfile', true, false));
        $this->put('panelalpha.Dockerfile.dockerignore', BuildContextIgnore::render(null, 'panelalpha.Dockerfile', true, true));
        $this->put('api.Dockerfile.dockerignore', "secrets\nlogs\n");

        $this->exclude()->write();

        $this->assertSame(' M api.Dockerfile.dockerignore', rtrim($this->git('status', '--porcelain')));
    }

    public function test_client_lines_are_kept_and_a_second_write_changes_nothing(): void
    {
        $this->gitInit();
        file_put_contents($this->checkout . '/.git/info/exclude', "*.swp\n");
        $this->put('.env', "A=1\n");

        $this->exclude()->write();
        $first = $this->excludeFile('.git/info/exclude');
        $this->exclude()->write();

        $this->assertStringStartsWith("*.swp\n", $first);
        $this->assertSame($first, $this->excludeFile('.git/info/exclude'));
    }

    public function test_nested_env_copies_placeholder_page_and_env_file_targets_are_listed(): void
    {
        $this->gitInit();
        $this->put('api/.env.example', "X=1\n");
        $this->put('docker-compose.yml', "services:\n  app:\n    image: nginx\n    env_file:\n      - config/app.env\n");
        $this->put('.panelalpha/app.json', "{}\n");
        $this->commitAll();

        $this->put('api/.env', "X=1\n");
        $this->put('config/app.env', '');
        $this->put('index.html', '<title>PanelAlpha — Ready</title>');
        $this->put('.panelalpha/entrypoint.sh', "#!/bin/sh\n");

        $this->exclude()->write();

        $lines = explode("\n", $this->excludeFile('.git/info/exclude'));
        $this->assertContains('/api/.env', $lines);
        $this->assertContains('/config/app.env', $lines);
        $this->assertContains('/index.html', $lines);
        $this->assertContains('/.panelalpha/entrypoint.sh', $lines);
        $this->assertSame('', $this->git('status', '--porcelain'));
    }

    public function test_a_real_index_page_is_not_listed(): void
    {
        $this->gitInit();
        $this->put('index.html', '<title>My shop</title>');

        $this->exclude()->write();

        $this->assertNotContains('/index.html', explode("\n", $this->excludeFile('.git/info/exclude')));
    }

    /**
     * Core sees every home and the engine's own files: an exclude file planted as a link to another project's file
     * would be copied into the checkout with the block, and a linked info folder would take the block into that home.
     */
    public function test_an_exclude_file_through_a_link_out_of_the_home_is_not_read(): void
    {
        $this->gitInit();
        mkdir($this->homeRoot . '/bob/info', 0777, true);
        file_put_contents($this->homeRoot . '/bob/secret.txt', "bob's secret\n");
        file_put_contents($this->homeRoot . '/bob/info/exclude', "bob's pattern\n");
        $info = $this->checkout . '/.git/info';
        @unlink($info . '/exclude');
        symlink($this->homeRoot . '/bob/secret.txt', $info . '/exclude');
        $this->assertSame([$info . '/exclude'], array_keys($this->writtenBlocks()));
        $this->assertStringNotContainsString("bob's secret", $this->writtenBlocks()[$info . '/exclude']);

        unlink($info . '/exclude');
        rmdir($info);
        symlink($this->homeRoot . '/bob/info', $info);
        $this->assertSame([], $this->writtenBlocks());
        $this->assertSame("bob's pattern\n", file_get_contents($this->homeRoot . '/bob/info/exclude'));
    }

    public function test_an_exclude_file_linked_inside_the_home_keeps_the_clients_patterns(): void
    {
        $this->gitInit();
        file_put_contents($this->homeRoot . '/alice/my-excludes', "*.swp\n");
        $exclude = $this->checkout . '/.git/info/exclude';
        @unlink($exclude);
        symlink($this->homeRoot . '/alice/my-excludes', $exclude);
        $this->put('.env', "A=1\n");

        $this->exclude()->write();

        $this->assertStringStartsWith("*.swp\n", (string) file_get_contents($exclude));
        $this->assertStringContainsString("\n/.env\n", (string) file_get_contents($exclude));
    }

    /** A gitfile can name any git directory: another home's, or the engine's own, gets no block. */
    public function test_a_gitfile_pointing_out_of_the_home_gets_no_block(): void
    {
        $this->shell(['git', 'init', '-q', $this->homeRoot . '/bob/repo']);
        $bobGit = $this->homeRoot . '/bob/repo/.git';
        file_put_contents($bobGit . '/info/exclude', "bob's pattern\n");
        file_put_contents($this->checkout . '/.git', 'gitdir: ' . $bobGit . "\n");
        $this->put('.env', "A=1\n");

        $this->assertSame([], $this->writtenBlocks());
        $this->exclude()->write();
        $this->assertSame("bob's pattern\n", file_get_contents($bobGit . '/info/exclude'));
    }

    public function test_checkout_whose_git_directory_is_a_gitfile_gets_the_block_in_that_directory(): void
    {
        $gitDir = $this->homeRoot . '/alice/separate-git-dir';
        $this->shell(['git', 'init', '-q', '--separate-git-dir=' . $gitDir, $this->checkout]);
        $this->put('.env', "A=1\n");

        $this->exclude()->write();

        $this->assertFileExists($this->checkout . '/.git');
        $this->assertStringContainsString("\n/.env\n", file_get_contents($gitDir . '/info/exclude'));
        $this->assertSame('', $this->git('status', '--porcelain'));
    }

    public function test_checkout_without_git_is_left_alone(): void
    {
        $this->put('.env', "A=1\n");

        $this->exclude()->write();

        $this->assertDirectoryDoesNotExist($this->checkout . '/.git');
    }

    public function test_checkout_inside_another_repository_does_not_touch_that_repository(): void
    {
        $this->shell(['git', 'init', '-q', $this->homeRoot]);
        file_put_contents($this->homeRoot . '/.git/info/exclude', "*.swp\n");
        $this->put('.env', "A=1\n");

        $this->exclude()->write();

        $this->assertSame("*.swp\n", file_get_contents($this->homeRoot . '/.git/info/exclude'));
    }

    public function test_a_deploy_writes_the_block_into_a_git_connected_checkout(): void
    {
        $this->gitInit();
        $this->put('docker-compose.panelalpha.yml', "services: {}\n");

        $this->exclude([
            'site_git' => ['project' => ['repo_url' => 'https://github.com/org/repo.git', 'branch' => 'main']],
        ])->writeForDeploy();
        $this->git('clean', '-fd');

        $this->assertFileExists($this->checkout . '/docker-compose.panelalpha.yml');
        $this->assertStringContainsString("\n/docker-compose.panelalpha.yml\n", $this->excludeFile('.git/info/exclude'));
    }

    public function test_a_deploy_leaves_a_checkout_it_does_not_manage_alone(): void
    {
        $this->gitInit();
        file_put_contents($this->checkout . '/.git/info/exclude', "*.swp\n");
        $this->put('.env', "A=1\n");

        $this->exclude([])->writeForDeploy();

        $this->assertSame("*.swp\n", $this->excludeFile('.git/info/exclude'));
    }

    public function test_a_lockfile_the_install_generates_is_not_the_clients_change(): void
    {
        $this->gitInit();
        $this->put('package.json', "{\"name\":\"shop\"}\n");
        $this->commitAll();

        $this->exclude()->write();
        $this->put('package-lock.json', "{\"lockfileVersion\": 3}\n");

        $this->assertSame('', $this->git('status', '--porcelain'));
        $this->assertContains('/package-lock.json', explode("\n", $this->excludeFile('.git/info/exclude')));
    }

    public function test_a_lockfile_the_repository_tracks_stays_the_clients_change(): void
    {
        $this->gitInit();
        $this->put('package.json', "{\"name\":\"shop\"}\n");
        $this->put('package-lock.json', "{\"lockfileVersion\": 3}\n");
        $this->commitAll();

        $this->exclude()->write();
        $this->put('package-lock.json', "{\"lockfileVersion\": 2}\n");

        $this->assertNotContains('/package-lock.json', explode("\n", $this->excludeFile('.git/info/exclude')));
        $this->assertSame(' M package-lock.json', rtrim($this->git('status', '--porcelain')));
    }

    public function test_a_composer_lockfile_a_lockless_php_build_mirrors_is_not_the_clients_change(): void
    {
        $this->gitInit();
        $this->put('composer.json', "{}\n");
        $this->put('artisan', "#!/usr/bin/env php\n");
        $this->commitAll();

        $this->exclude()->write();
        $this->put('composer.lock', "{\"_readme\": []}\n");

        $this->assertSame('', $this->git('status', '--porcelain'));
    }

    public function test_a_dependency_folder_the_install_writes_is_not_the_clients_change(): void
    {
        $this->gitInit();
        $this->put('package.json', "{\"name\":\"shop\",\"scripts\":{\"start\":\"node app.js\"}}\n");
        $this->put('yarn.lock', "# yarn lockfile v1\n");
        $this->commitAll();

        $this->exclude()->write();
        $this->put('node_modules/express/index.js', "module.exports = {};\n");
        $this->put('vendor/composer/installed.php', "<?php return [];\n");

        $lines = explode("\n", $this->excludeFile('.git/info/exclude'));
        $this->assertContains('/node_modules', $lines);
        $this->assertContains('/vendor', $lines);
        $this->assertSame('', $this->git('status', '--porcelain'));
    }

    public function test_a_dependency_folder_the_repository_commits_stays_the_clients_change(): void
    {
        $this->gitInit();
        $this->put('vendor/lib.php', "<?php\n");
        $this->commitAll();

        $this->exclude()->write();
        $this->put('vendor/other.php', "<?php\n");

        $this->assertNotContains('/vendor', explode("\n", $this->excludeFile('.git/info/exclude')));
        $this->assertSame('?? vendor/other.php', rtrim($this->git('status', '--porcelain')));
    }

    /** An `app_root` installs beside its own manifest, the depth the lockfiles are looked for at. */
    public function test_a_dependency_folder_beside_an_app_roots_manifest_is_not_the_clients_change(): void
    {
        $this->gitInit();
        $this->put('README.md', "# shop\n");
        $this->put('frontend/package.json', "{\"name\":\"shop\"}\n");
        $this->put('api/composer.json', "{}\n");
        $this->put('api/vendor/lib.php', "<?php\n");
        $this->put('docs/index.md', "# docs\n");
        $this->commitAll();

        $this->exclude()->write();
        $this->put('frontend/node_modules/express/index.js', "module.exports = {};\n");
        $this->put('api/vendor/other.php', "<?php\n");

        $lines = explode("\n", $this->excludeFile('.git/info/exclude'));
        $this->assertContains('/frontend/node_modules', $lines);
        $this->assertNotContains('/api/vendor', $lines, 'the repository tracks a file in it');
        $this->assertNotContains('/docs/node_modules', $lines, 'no manifest beside it');
        $this->assertSame('?? api/vendor/other.php', rtrim($this->git('status', '--porcelain')));
    }

    /**
     * Build output (`site/` of docker/getting-started) and files the start writes (WordPress/WordPress) keep the checkout
     * clean for change-branch and pull, and a revert's `clean -fd` keeps them. Both `git status --porcelain` and pull's
     * overwrite check `ls-files --others --exclude-standard` are asserted.
     */
    public function test_what_a_deploy_writes_after_preparing_leaves_the_checkout_clean_and_a_revert_keeps_it(): void
    {
        $this->gitInit();
        $this->put('mkdocs.yml', "site_name: Getting started\n");
        $this->put('docs/index.md', "# Hello\n");
        $this->commitAll();
        $this->put('notes.txt', "the client's own, there before the deploy\n");

        $this->deploy(function (): void {
            $this->put('site/index.html', '<h1>Hello</h1>');
            $this->put('site/assets/app.css', 'body{}');
            $this->put('docs/generated.html', '<p>written by the build beside a tracked file</p>');
            $this->put('config/app.env', '');
        });

        $this->assertSame('?? notes.txt', rtrim($this->git('status', '--porcelain')), 'only the client\'s file is a change');
        $this->assertSame("notes.txt\0", $this->git('ls-files', '--others', '--exclude-standard', '-z'));

        $this->git('reset', '--hard', 'HEAD');
        $this->git('clean', '-fd');
        $this->assertFileExists($this->checkout . '/site/index.html', 'a revert keeps what the site serves');
        $this->assertFileExists($this->checkout . '/docs/generated.html');
        $this->assertFileDoesNotExist($this->checkout . '/notes.txt');

        $this->put('docs/index.md', "# Edited by the client\n");
        $this->put('docs/new-page.md', "# New\n");
        $this->assertSame(
            [' M docs/index.md', '?? docs/new-page.md'],
            explode("\n", rtrim($this->git('status', '--porcelain'))),
            'a real edit after the deploy is still the client\'s change',
        );
    }

    public function test_a_redeploy_that_rebuilds_the_output_keeps_it_listed_until_the_repository_tracks_it(): void
    {
        $this->gitInit();
        $this->put('mkdocs.yml', "site_name: Getting started\n");
        $this->commitAll();

        $this->deploy(fn () => $this->put('site/index.html', '<h1>v1</h1>'));
        $this->deploy(function (): void {
            $this->removeTree($this->checkout . '/site');
            $this->put('site/index.html', '<h1>v2</h1>');
        });

        $this->assertSame('', $this->git('status', '--porcelain'));
        $this->assertContains('/site/', explode("\n", $this->excludeFile('.git/info/exclude')));

        $this->git('add', '-f', 'site/index.html');
        $this->commitAll();
        $this->deploy(static function (): void {
        });
        $this->put('site/extra.html', '<p>the client\'s</p>');

        $this->assertNotContains('/site/', explode("\n", $this->excludeFile('.git/info/exclude')));
        $this->assertSame('?? site/extra.html', rtrim($this->git('status', '--porcelain')), 'site/ is the repository\'s now');
    }

    public function test_a_checkout_no_deploy_rebuilds_from_gets_no_deploy_list(): void
    {
        $this->gitInit();
        $this->put('README.md', "# site\n");
        $this->commitAll();

        $exclude = $this->exclude([]);
        $before = $exclude->untrackedBeforeDeploy();
        $this->put('site/index.html', '<h1>Hello</h1>');
        $exclude->writeAfterDeploy($before);

        $this->assertNull($before);
        $this->assertSame('?? site/', rtrim($this->git('status', '--porcelain')));
    }

    /**
     * One deploy as DindDeployMechanics runs it: the untracked paths listed before the prepare, the prepare's block,
     * then the build and start ($build), then the block again with what they wrote.
     */
    private function deploy(\Closure $build): void
    {
        $before = $this->exclude()->untrackedBeforeDeploy();
        $this->assertIsArray($before);
        $this->exclude()->writeForDeploy();
        $build();
        $this->exclude()->writeAfterDeploy($before);
    }

    /**
     * @param array<string, mixed>|null $git the account's git details; git_repo when null
     */
    private function exclude(?array $git = null): EngineArtifactExclude
    {
        $git = new TestableGitRepository($this->dind($git), function (array $command): string {
            return $this->shell($command);
        });

        return new EngineArtifactExclude($git, static function (string $path, string $contents): void {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
        });
    }

    /** @return array<string, string> path => contents of what a write of the block was asked to write */
    private function writtenBlocks(): array
    {
        $written = [];
        $git = new TestableGitRepository($this->dind(), function (array $command): string {
            return $this->shell($command);
        });
        (new EngineArtifactExclude($git, static function (string $path, string $contents) use (&$written): void {
            $written[$path] = $contents;
        }))->write();

        return $written;
    }

    private function gitInit(): void
    {
        $this->shell(['git', 'init', '-q', $this->checkout]);
    }

    private function commitAll(): void
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-q', '-m', 'init');
    }

    private function git(string ...$args): string
    {
        return $this->shell(['git', '-C', $this->checkout, ...$args]);
    }

    /**
     * @param list<string> $command
     */
    private function shell(array $command): string
    {
        $process = new Process($command);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException($process->getErrorOutput() ?: $process->getOutput());
        }

        return $process->getOutput();
    }

    private function put(string $relative, string $contents): void
    {
        $path = $this->checkout . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    private function excludeFile(string $relative): string
    {
        return (string) file_get_contents($this->checkout . '/' . $relative);
    }

    /**
     * @param array<string, mixed>|null $git
     */
    private function dind(?array $git = null): Dind
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails([
            'template' => 'dind',
            'UID' => 1000,
            'GID' => 1000,
            ...($git ?? ['git_repo' => 'https://github.com/org/repo.git']),
        ]);

        $runtime = (new ProjectAggregate($this->system(), $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }

    private function system(): System
    {
        return new class ($this->tmpRoot, $this->homeRoot) extends System {
            public function __construct(
                private string $engineRoot,
                private string $homesRoot,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->homesRoot;
            }
        };
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            // git marks its objects read-only, which Windows refuses to unlink.
            @chmod($item->getPathname(), 0777);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
