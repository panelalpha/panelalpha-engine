<?php

namespace Tests\Integration\Deploy\Platform\Dockerfile;

use App\Lib\Deploy\Platform\Dockerfile\BuildRecipe;
use App\Lib\Deploy\Platform\Dockerfile\NodeInstallLayer;
use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use Tests\TestCase;

/**
 * The layer that turns a lockfile into node_modules.
 *
 * The ordering here is what makes a warm deploy fast: manifests are copied
 * ahead of the source, so BuildKit reuses the whole install whenever only
 * application code changed. Copying the source first would invalidate the
 * install on every commit, which is a two-minute npm ci on every push.
 *
 * Workspaces give that up on purpose - npm and bun need every
 * `apps/*​/package.json` before they can link anything.
 */
class NodeInstallLayerTest extends TestCase
{
    /**
     * @param array<string, true> $files
     */
    private function render(array $files, string $install = 'npm ci', string $manager = ''): string
    {
        $decision = $manager === '' ? [] : ['package_manager' => $manager];

        return (new NodeInstallLayer(new BuildRecipe($decision, $files), $install))->render();
    }

    public function test_the_manifests_are_copied_before_the_source(): void
    {
        $layer = $this->render(['package.json' => true, 'package-lock.json' => true]);

        $this->assertLessThan(
            strpos($layer, 'COPY . .'),
            strpos($layer, 'COPY package-lock.json ./'),
            'the lockfile must be copied before the source'
        );
    }

    public function test_the_install_runs_before_the_source_is_copied(): void
    {
        // The whole point: a code-only change leaves this layer cached.
        $layer = $this->render(['package.json' => true, 'package-lock.json' => true]);

        $this->assertLessThan(strpos($layer, 'COPY . .'), strpos($layer, 'RUN npm ci'));
    }

    public function test_each_package_managers_lockfile_is_the_one_copied(): void
    {
        foreach ([
            'pnpm' => 'pnpm-lock.yaml',
            'yarn' => 'yarn.lock',
            'bun' => 'bun.lock',
        ] as $manager => $lockfile) {
            $layer = $this->render(['package.json' => true, $lockfile => true], 'install', $manager);

            $this->assertStringContainsString("COPY {$lockfile} ./", $layer, $manager);
        }
    }

    public function test_extra_configuration_files_are_copied_when_present(): void
    {
        // An .npmrc naming a private registry has to be there before the
        // install runs, or the install fails resolving.
        $layer = $this->render([
            'package.json' => true,
            'package-lock.json' => true,
            '.npmrc' => true,
            'bunfig.toml' => true,
        ]);

        $this->assertStringContainsString('COPY .npmrc ./', $layer);
        $this->assertStringContainsString('COPY bunfig.toml ./', $layer);
    }

    public function test_a_configuration_file_the_project_lacks_is_not_copied(): void
    {
        // COPY of a missing path fails the build.
        $layer = $this->render(['package.json' => true, 'package-lock.json' => true]);

        $this->assertStringNotContainsString('.npmrc', $layer);
        $this->assertStringNotContainsString('pnpm-workspace.yaml', $layer);
    }

    /**
     * Zigbee2mqtt ships `.npmrc` and lists it in its own
     * `.dockerignore`, so BuildKit has no `/.npmrc` to COPY.
     */
    public function test_a_file_the_projects_dockerignore_drops_is_not_copied(): void
    {
        $dir = sys_get_temp_dir() . '/node-install-ignore-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/.dockerignore', ".eslintignore\n.git\n.npmrc\nnode_modules\n");

        try {
            $layer = (new NodeInstallLayer(
                new BuildRecipe(['package_manager' => 'pnpm'], ['package.json' => true, 'pnpm-lock.yaml' => true, '.npmrc' => true], $dir),
                'pnpm install --frozen-lockfile'
            ))->render();

            $this->assertStringNotContainsString('COPY .npmrc', $layer);
            $this->assertStringContainsString('COPY pnpm-lock.yaml ./', $layer);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_a_project_with_no_lockfile_copies_only_its_manifest(): void
    {
        $layer = $this->render(['package.json' => true]);

        $this->assertStringContainsString('COPY package.json ./', $layer);
        $this->assertStringContainsString('--mount=type=cache,target=/root/.npm', $layer);
        $this->assertStringContainsString('npm ci', $layer);
    }

    public function test_git_hook_scripts_are_stripped_before_installing(): void
    {
        // husky's prepare script runs during install and fails in a container
        // with no .git, taking the build with it.
        $layer = $this->render(['package.json' => true, 'package-lock.json' => true]);

        $this->assertLessThan(strpos($layer, 'npm ci'), strpos($layer, 'RUN '));
        $this->assertMatchesRegularExpression('/RUN .+\n.*RUN .*npm ci/', $layer);
    }

    public function test_a_workspace_copies_the_tree_first(): void
    {
        // npm cannot link workspaces it cannot see, so this one gives up the
        // cache deliberately rather than failing to install.
        $layer = $this->render([
            'package.json' => true,
            'package-lock.json' => true,
            'pnpm-workspace.yaml' => true,
        ]);

        $this->assertStringStartsWith('COPY . .', $layer);
        $this->assertStringNotContainsString('COPY package.json ./', $layer);
    }

    public function test_a_workspace_still_installs_after_stripping_hooks(): void
    {
        $layer = $this->render([
            'package.json' => true,
            'pnpm-workspace.yaml' => true,
        ], 'pnpm install --frozen-lockfile', 'pnpm');

        $this->assertStringContainsString('pnpm install --frozen-lockfile', $layer);
        $this->assertStringContainsString('target=/root/.local/share/pnpm/store', $layer);
    }

    /**
     * @param array<string, string> $scripts
     */
    private function renderWithScripts(array $scripts): string
    {
        return $this->renderWithPackage(
            ['scripts' => $scripts],
            ['package.json' => true, 'package-lock.json' => true],
            'npm ci',
            'npm'
        );
    }

    /**
     * @param array<string, mixed> $package
     * @param array<string, true> $files
     */
    private function renderWithPackage(array $package, array $files, string $install, string $manager): string
    {
        $dir = sys_get_temp_dir() . '/pa-install-layer-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/package.json', json_encode($package));
        try {
            return (new NodeInstallLayer(
                new BuildRecipe(['package_manager' => $manager], $files, $dir),
                $install
            ))->render();
        } finally {
            @unlink($dir . '/package.json');
            @rmdir($dir);
        }
    }

    /**
     * teikei's root `install` runs `lerna exec`, which needs lerna.json;
     * jitsi-meet's `postinstall` runs patch-package, which needs patches/.
     * Before the tree is copied the first fails and the second silently
     * applies nothing.
     */
    public function test_a_root_install_script_gets_the_tree_first(): void
    {
        foreach ([
            'install' => 'lerna exec -- npm ci --legacy-peer-deps',
            'postinstall' => 'patch-package --error-on-fail && jetify',
            'preinstall' => 'npx only-allow npm',
            'prepare' => 'npm run build',
        ] as $name => $script) {
            $layer = $this->renderWithScripts([$name => $script, 'build' => 'tsc']);

            $this->assertStringStartsWith('COPY . .', $layer, $name);
            $this->assertStringNotContainsString('COPY package.json ./', $layer, $name);
        }
    }

    /** A git-hook installer is stripped anyway, so it keeps the cached layer. */
    public function test_git_hook_lifecycle_scripts_keep_the_manifests_first_layer(): void
    {
        $layer = $this->renderWithScripts(['prepare' => 'husky', 'postinstall' => 'lefthook install', 'build' => 'tsc']);

        $this->assertStringStartsWith('COPY package.json ./', $layer);
        $this->assertLessThan(strpos($layer, 'COPY . .'), strpos($layer, 'RUN npm ci'));
    }

    /**
     * The half of a mixed lifecycle script the strip keeps (`prisma generate && npx simple-git-hooks`)
     * reads the repository, so it cannot run in the manifests-first layer either.
     */
    public function test_a_lifecycle_script_with_a_kept_half_gets_the_tree_first(): void
    {
        $layer = $this->renderWithScripts(['postinstall' => 'prisma generate && npx simple-git-hooks', 'build' => 'next build']);

        $this->assertStringStartsWith('COPY . .', $layer);
        $this->assertStringNotContainsString('COPY package.json ./', $layer);
    }

    public function test_the_strip_also_reads_the_root_install_script(): void
    {
        $this->assertStringContainsString('"install"', JsPackageManager::dockerfileStripGitHookScriptsCommand('npm'));
        $stripped = JsPackageManager::stripGitHookInstallerScripts([
            'scripts' => ['install' => 'husky install', 'build' => 'tsc'],
        ]);
        $this->assertSame(['build' => 'tsc'], $stripped['scripts']);
    }

    /**
     * bun and pnpm read `patchedDependencies` during the install, not a script after it, so the
     * manifests-first layer cannot work: gno stopped at `patch file not found` although the patch
     * file is committed to the repository.
     */
    public function test_declared_patched_dependencies_get_the_tree_before_the_install(): void
    {
        foreach ([
            'bun' => ['patchedDependencies' => ['evalite@1.0.0-beta.16' => 'patches/evalite@1.0.0-beta.16.patch']],
            'pnpm' => ['pnpm' => ['patchedDependencies' => ['foo@1.0.0' => 'patches/foo.patch']]],
            'yarn' => ['resolutions' => ['foo' => 'patch:foo@npm%3A1.0.0#./patches/foo.patch']],
        ] as $manager => $package) {
            $layer = $this->renderWithPackage(
                $package,
                ['package.json' => true, 'bun.lock' => true],
                'bun install',
                $manager
            );

            $this->assertStringStartsWith('COPY . .', $layer, $manager);
            $this->assertStringNotContainsString('COPY package.json ./', $layer, $manager);
        }
    }

    /**
     * A dependency that is a path in the repository is read by the manager during the install, so it needs
     * the tree as patches do: jit declared `"schway": "file:vendor/schway-1.0.0-rc.2-39194f7.tgz"` and bun
     * answered `error: ENOENT extracting tarball from schway`.
     */
    public function test_local_dependencies_get_the_tree_before_the_install(): void
    {
        foreach ([
            'file tarball' => ['dependencies' => ['schway' => 'file:vendor/schway-1.0.0-rc.2-39194f7.tgz']],
            'link dir' => ['devDependencies' => ['ui' => 'link:../ui']],
            'portal' => ['resolutions' => ['ui' => 'portal:../ui']],
            'relative path' => ['dependencies' => ['lib' => './packages/lib']],
            'pnpm override' => ['pnpm' => ['overrides' => ['lib' => 'file:vendor/lib.tgz']]],
        ] as $case => $package) {
            $layer = $this->renderWithPackage(
                $package,
                ['package.json' => true, 'bun.lock' => true],
                'bun install',
                'bun'
            );

            $this->assertStringStartsWith('COPY . .', $layer, $case);
            $this->assertStringNotContainsString('COPY package.json ./', $layer, $case);
        }
    }

    /** A project with no patches keeps the cached install layer. */
    public function test_a_project_without_patches_keeps_the_manifests_first_layer(): void
    {
        $layer = $this->renderWithPackage(
            [
                'dependencies' => ['react' => '^18.3.1', 'tarball' => 'https://example.com/pkg-1.0.0.tgz'],
                'patchedDependencies' => [],
            ],
            ['package.json' => true, 'bun.lock' => true],
            'bun install',
            'bun'
        );

        $this->assertStringStartsWith('COPY package.json ./', $layer);
        $this->assertStringContainsString('COPY bun.lock ./', $layer);
        $this->assertLessThan(strpos($layer, 'COPY . .'), strpos($layer, 'RUN bun install'));
    }
}
