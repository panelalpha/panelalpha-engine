<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * Unit tests for JsPackageManager.
 *
 * The class has no Laravel dependencies, so this test extends the plain
 * PHPUnit TestCase — no app boot required.
 */
class JsPackageManagerTest extends TestCase
{
    public function test_detect_package_manager_prefers_lockfiles_over_package_manager_field(): void
    {
        $this->assertSame('bun', JsPackageManager::detectPackageManager(['bun.lock' => true]));
        $this->assertSame('bun', JsPackageManager::detectPackageManager(['bun.lockb' => true]));
        $this->assertSame('pnpm', JsPackageManager::detectPackageManager(['pnpm-lock.yaml' => true]));
        $this->assertSame('yarn', JsPackageManager::detectPackageManager(['yarn.lock' => true]));
        $this->assertSame('npm', JsPackageManager::detectPackageManager(['package-lock.json' => true]));
        $this->assertSame('npm', JsPackageManager::detectPackageManager(['npm-shrinkwrap.json' => true]));

        // No lockfile at all: packageManager field decides.
        $this->assertSame('pnpm', JsPackageManager::detectPackageManager([], ['packageManager' => 'pnpm@9.1.0']));
        $this->assertSame('yarn', JsPackageManager::detectPackageManager([], ['packageManager' => 'yarn@4.0.0']));
        $this->assertSame('bun', JsPackageManager::detectPackageManager([], ['packageManager' => 'bun@1.1.0']));

        // Neither lockfile nor field nor workspace file: npm.
        $this->assertSame('npm', JsPackageManager::detectPackageManager([]));

        // A lockfile present outranks a conflicting packageManager field.
        $this->assertSame(
            'yarn',
            JsPackageManager::detectPackageManager(['yarn.lock' => true], ['packageManager' => 'pnpm@9.0.0'])
        );
    }

    /** Lovable commits bun.lockb beside package-lock.json and documents `npm install`. */
    public function test_a_bun_lockfile_beside_package_lock_is_npm(): void
    {
        $files = ['bun.lockb' => true, 'package-lock.json' => true];
        $package = ['scripts' => ['dev' => 'vite', 'build' => 'vite build', 'start' => 'node server.js']];

        $this->assertSame('npm', JsPackageManager::detectPackageManager($files, $package));
        $this->assertSame('npm', JsPackageManager::detectPackageManager(['bun.lock' => true, 'package-lock.json' => true]));
        $this->assertSame('npm', JsPackageManager::detectPackageManager(['bun.lockb' => true, 'npm-shrinkwrap.json' => true]));
        $this->assertTrue(JsPackageManager::prefersNpmOverBunLockfile($files, $package));
    }

    public function test_a_project_that_asks_for_bun_keeps_bun_beside_package_lock(): void
    {
        $files = ['bun.lockb' => true, 'package-lock.json' => true];

        foreach ([
            'packageManager' => ['packageManager' => 'bun@1.1.0'],
            'engines' => ['engines' => ['bun' => '>=1.1']],
            'bun-types' => ['devDependencies' => ['bun-types' => '^1.1.0']],
            '@types/bun' => ['devDependencies' => ['@types/bun' => 'latest']],
            'script' => ['scripts' => ['dev' => 'bun --hot src/index.ts']],
            'bunx script' => ['scripts' => ['build' => 'tsc && bunx vite build']],
            'env-prefixed script' => ['scripts' => ['start' => 'NODE_ENV=production bun run server.ts']],
        ] as $case => $package) {
            $this->assertSame('bun', JsPackageManager::detectPackageManager($files, $package), $case);
            $this->assertFalse(JsPackageManager::prefersNpmOverBunLockfile($files, $package), $case);
        }
    }

    /** A script mentioning a word that merely contains "bun" is not Bun. */
    public function test_a_script_naming_something_else_is_not_bun(): void
    {
        $this->assertSame('npm', JsPackageManager::detectPackageManager(
            ['bun.lock' => true, 'package-lock.json' => true],
            ['scripts' => ['bundle' => 'rollup -c', 'lint' => 'eslint bundle/']]
        ));
    }

    /**
     * tealios/errata gitignores bun.lock and builds with `bun install --frozen-lockfile && vite build`: npm's fresh
     * install refused its peer ranges with ERESOLVE (react-router-devtools ^1.132 resolving to a release that peers a
     * newer react-router than the pinned one), while bun installs the same manifest.
     */
    public function test_a_project_without_a_lockfile_that_asks_for_bun_is_bun(): void
    {
        foreach ([
            'engines' => ['engines' => ['bun' => '>=1.1']],
            '@types/bun' => ['devDependencies' => ['@types/bun' => 'latest']],
            'errata build script' => ['scripts' => ['build' => 'bun install --frozen-lockfile && vite build']],
            'bunx script' => ['scripts' => ['build' => 'tsc && bunx vite build']],
        ] as $case => $package) {
            $this->assertSame('bun', JsPackageManager::detectPackageManager([], $package), $case);
        }

        // Nothing that asks for Bun, or a word that merely contains "bun": still npm.
        $this->assertSame('npm', JsPackageManager::detectPackageManager([], ['scripts' => ['build' => 'vite build']]));
        $this->assertSame('npm', JsPackageManager::detectPackageManager([], ['scripts' => ['bundle' => 'rollup -c']]));

        // Any lockfile, a packageManager field or a pnpm-workspace.yaml still decides first.
        $bunScripts = ['scripts' => ['dev' => 'bun --hot src/index.ts']];
        $this->assertSame('npm', JsPackageManager::detectPackageManager(['package-lock.json' => true], $bunScripts));
        $this->assertSame('yarn', JsPackageManager::detectPackageManager(['yarn.lock' => true], $bunScripts));
        $this->assertSame('pnpm', JsPackageManager::detectPackageManager(['pnpm-workspace.yaml' => true], $bunScripts));
        $this->assertSame(
            'pnpm',
            JsPackageManager::detectPackageManager([], $bunScripts + ['packageManager' => 'pnpm@9.1.0'])
        );
    }

    /**
     * certd/certd gitignores every lockfile and keeps pnpm-workspace.yaml: only pnpm reads that file, while npm's
     * strict peer resolution aborts on the workspace's own dev dependencies (pinia 2 against
     * pinia-plugin-persistedstate, which peers pinia >= 3).
     */
    public function test_a_pnpm_workspace_file_without_a_lockfile_is_pnpm(): void
    {
        $this->assertSame('pnpm', JsPackageManager::detectPackageManager(['pnpm-workspace.yaml' => true]));
        $this->assertSame(
            'pnpm',
            JsPackageManager::detectPackageManager(['pnpm-workspace.yaml' => true, 'package.json' => true])
        );

        // A lockfile still wins, and so does a packageManager field: both say which manager wrote what.
        $this->assertSame(
            'npm',
            JsPackageManager::detectPackageManager(['pnpm-workspace.yaml' => true, 'package-lock.json' => true])
        );
        $this->assertSame(
            'yarn',
            JsPackageManager::detectPackageManager(['pnpm-workspace.yaml' => true, 'yarn.lock' => true])
        );
        $this->assertSame(
            'yarn',
            JsPackageManager::detectPackageManager(
                ['pnpm-workspace.yaml' => true],
                ['packageManager' => 'yarn@4.1.0']
            )
        );
    }

    public function test_other_lockfile_pairs_are_unchanged(): void
    {
        $this->assertSame('bun', JsPackageManager::detectPackageManager(['bun.lockb' => true]));
        $this->assertSame('pnpm', JsPackageManager::detectPackageManager(['pnpm-lock.yaml' => true, 'package-lock.json' => true]));
        $this->assertSame('yarn', JsPackageManager::detectPackageManager(['yarn.lock' => true, 'package-lock.json' => true]));
        $this->assertFalse(JsPackageManager::prefersNpmOverBunLockfile(['package-lock.json' => true]));
    }

    public function test_script_command_per_package_manager(): void
    {
        $this->assertSame('npm run build', JsPackageManager::scriptCommand('npm', 'build'));
        $this->assertSame('npm start', JsPackageManager::scriptCommand('npm', 'start'));
        $this->assertSame('yarn build', JsPackageManager::scriptCommand('yarn', 'build'));
        $this->assertSame('yarn start', JsPackageManager::scriptCommand('yarn', 'start'));
        $this->assertSame('pnpm run build', JsPackageManager::scriptCommand('pnpm', 'build'));
        $this->assertSame('pnpm start', JsPackageManager::scriptCommand('pnpm', 'start'));
        $this->assertSame('bun run build', JsPackageManager::scriptCommand('bun', 'build'));
        $this->assertSame('bun run start', JsPackageManager::scriptCommand('bun', 'start'));
    }

    public function test_lockfile_name_per_package_manager(): void
    {
        $this->assertSame('bun.lock', JsPackageManager::lockfileName('bun', ['bun.lock' => true]));
        $this->assertSame('bun.lockb', JsPackageManager::lockfileName('bun', ['bun.lockb' => true]));
        $this->assertNull(JsPackageManager::lockfileName('bun', []));
        $this->assertSame('pnpm-lock.yaml', JsPackageManager::lockfileName('pnpm', ['pnpm-lock.yaml' => true]));
        $this->assertNull(JsPackageManager::lockfileName('pnpm', []));
        $this->assertSame('yarn.lock', JsPackageManager::lockfileName('yarn', ['yarn.lock' => true]));
        $this->assertSame('package-lock.json', JsPackageManager::lockfileName('npm', ['package-lock.json' => true]));
        $this->assertSame('npm-shrinkwrap.json', JsPackageManager::lockfileName('npm', ['npm-shrinkwrap.json' => true]));
        $this->assertNull(JsPackageManager::lockfileName('npm', []));
    }

    public function test_install_command_npm_uses_ci_with_lockfile_and_install_without(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund',
            JsPackageManager::installCommand('npm', ['package-lock.json' => true])
        );
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 npm install --no-audit --no-fund',
            JsPackageManager::installCommand('npm', [])
        );
    }

    public function test_install_command_yarn_frozen_lockfile_when_present(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --frozen-lockfile --ignore-engines',
            JsPackageManager::installCommand('yarn', ['yarn.lock' => true])
        );
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --ignore-engines',
            JsPackageManager::installCommand('yarn', [])
        );
    }

    /**
     * Yarn 1 refuses to install when any package in the tree, transitive ones included, declares an `engines.node` the
     * running Node does not satisfy; npm ignores the field. mybucks-online/app depends on a package wanting `>=24`.
     */
    public function test_install_command_yarn_classic_ignores_engines(): void
    {
        $this->assertStringContainsString(
            '--ignore-engines',
            JsPackageManager::installCommand(
                'yarn',
                ['yarn.lock' => true],
                ['packageManager' => 'yarn@1.22.22']
            )
        );
    }

    /**
     * Berry does not enforce `engines` at all, and `--ignore-engines` is not
     * one of its options -- passing it would fail a project that installs fine.
     */
    public function test_install_command_yarn_berry_never_gets_ignore_engines(): void
    {
        $this->assertStringNotContainsString(
            '--ignore-engines',
            JsPackageManager::installCommand(
                'yarn',
                ['yarn.lock' => true],
                ['packageManager' => 'yarn@4.18.0']
            )
        );
        $this->assertStringNotContainsString(
            '--ignore-engines',
            JsPackageManager::installCommand('yarn', ['yarn.lock' => true, '.yarnrc.yml' => true])
        );
    }

    /**
     * Yarn Berry removed `--frozen-lockfile` in favour of `--immutable` and
     * exits non-zero (YN0050) on the old spelling, so a Berry project needs
     * the newer flag. The authoritative signal is `packageManager`, which
     * corepack itself honours.
     */
    public function test_install_command_yarn_berry_uses_immutable(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --immutable',
            JsPackageManager::installCommand(
                'yarn',
                ['yarn.lock' => true],
                ['packageManager' => 'yarn@4.18.0']
            )
        );
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --immutable',
            JsPackageManager::installCommand(
                'yarn',
                ['yarn.lock' => true],
                ['packageManager' => 'yarn@3.2.1']
            )
        );
    }

    /**
     * Corepack reads `packageManager` and refuses to run any other version, so
     * it outranks the other two signals even when they point at Berry.
     */
    public function test_install_command_yarn_classic_package_manager_field_wins(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --frozen-lockfile --ignore-engines',
            JsPackageManager::installCommand('yarn', ['yarn.lock' => true], [
                'packageManager' => 'yarn@1.22.22',
            ])
        );
    }

    /** `.yarnrc.yml` is read only by Yarn 2+, so its presence is Berry. */
    public function test_install_command_yarn_berry_detected_from_yarnrc_yml(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --immutable',
            JsPackageManager::installCommand('yarn', ['yarn.lock' => true, '.yarnrc.yml' => true])
        );
    }

    /**
     * A repo that says nothing about its Yarn major keeps the pre-existing
     * behaviour: `--frozen-lockfile`, which is what Yarn 1 needs and what a
     * project with no Berry signal most likely is.
     */
    public function test_install_command_yarn_falls_back_to_frozen_without_a_version_signal(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 ' . JsPackageManager::ENSURE_COREPACK . ' && corepack enable && yarn install --frozen-lockfile --ignore-engines',
            JsPackageManager::installCommand('yarn', ['yarn.lock' => true], ['name' => 'app'])
        );
    }

    /** npm, pnpm and bun are untouched by the Yarn major. */
    public function test_install_command_other_package_managers_unchanged_by_yarn_flag(): void
    {
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund',
            JsPackageManager::installCommand('npm', ['package-lock.json' => true], ['packageManager' => 'yarn@4.18.0'])
        );
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 npm install --no-audit --no-fund',
            JsPackageManager::installCommand('npm', [])
        );
        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 bun install',
            JsPackageManager::installCommand('bun', ['bun.lock' => true], ['packageManager' => 'yarn@4.18.0'])
        );

        $pnpm = JsPackageManager::installCommand('pnpm', ['pnpm-lock.yaml' => true], ['packageManager' => 'pnpm@10.9.0']);
        $this->assertStringContainsString('pnpm install --frozen-lockfile', $pnpm);
        $this->assertStringNotContainsString('--immutable', $pnpm);
    }

    public function test_install_command_bun_never_uses_frozen_lockfile(): void
    {
        // Lockfiles committed under an older Bun disagree with oven/bun:1, so
        // bun install must never pass --frozen-lockfile regardless of lockfile.
        $withLock = JsPackageManager::installCommand('bun', ['bun.lock' => true]);
        $withoutLock = JsPackageManager::installCommand('bun', []);

        $this->assertStringNotContainsString('frozen-lockfile', $withLock);
        $this->assertSame($withLock, $withoutLock);
        $this->assertStringContainsString('bun install', $withLock);
    }

    public function test_install_command_pnpm_pins_via_corepack_and_allows_builds_on_recent_versions(): void
    {
        $command = JsPackageManager::installCommand('pnpm', ['pnpm-lock.yaml' => true], [
            'packageManager' => 'pnpm@10.9.0',
        ]);

        $this->assertStringContainsString('corepack prepare pnpm@10.9.0 --activate', $command);
        $this->assertStringContainsString('--frozen-lockfile', $command);
        $this->assertStringContainsString('--dangerously-allow-all-builds', $command);
    }

    public function test_install_command_pnpm_omits_dangerously_allow_all_builds_before_10_9(): void
    {
        $command = JsPackageManager::installCommand('pnpm', [], [
            'packageManager' => 'pnpm@10.8.0',
        ]);

        $this->assertStringNotContainsString('--dangerously-allow-all-builds', $command);
    }

    /** pnpm 10 reads package.json `pnpm`: the project's own policy stands, and the flag would conflict with it. */
    public function test_install_command_pnpm_10_keeps_a_package_json_build_policy(): void
    {
        $command = JsPackageManager::installCommand('pnpm', ['pnpm-lock.yaml' => true], [
            'packageManager' => 'pnpm@10.18.0',
            'pnpm' => ['onlyBuiltDependencies' => ['esbuild']],
        ]);

        $this->assertStringNotContainsString('--dangerously-allow-all-builds', $command);
    }

    /** pnpm 11+ ignores package.json `pnpm`, so that policy is none to it and the install needs the flag. */
    public function test_install_command_pnpm_11_allows_builds_despite_a_package_json_build_policy(): void
    {
        $command = JsPackageManager::installCommand('pnpm', ['pnpm-lock.yaml' => true], [
            'packageManager' => 'pnpm@11.2.0',
            'pnpm' => ['onlyBuiltDependencies' => ['better-sqlite3', 'esbuild']],
        ]);

        $this->assertStringContainsString('corepack prepare pnpm@11.2.0 --activate', $command);
        $this->assertStringContainsString('--dangerously-allow-all-builds', $command);
    }

    public function test_install_command_pnpm_defaults_to_pnpm_10_when_field_absent(): void
    {
        $command = JsPackageManager::installCommand('pnpm', []);

        $this->assertStringContainsString('corepack prepare pnpm@10 --activate', $command);
        // Bare "pnpm@10" (no minor) means latest 10.x, which is >= 10.9.
        $this->assertStringContainsString('--dangerously-allow-all-builds', $command);
    }

    public function test_with_ci_install_env_is_idempotent(): void
    {
        $once = JsPackageManager::withCiInstallEnv('npm install');
        $twice = JsPackageManager::withCiInstallEnv($once);

        $this->assertSame('HUSKY=0 LEFTHOOK=0 CI=1 npm install', $once);
        $this->assertSame($once, $twice);
        $this->assertSame('', JsPackageManager::withCiInstallEnv(''));
    }

    public function test_is_git_hook_installer_script_matches_known_tools(): void
    {
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('lefthook install'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('husky install'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('husky'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('simple-git-hooks'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('yorkie'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('pre-commit install'));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('prisma generate'));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript(''));
    }

    /** Hook wiring written by hand, which no tool name covers: a build has no `.git` and may have no git binary. */
    public function test_is_git_hook_installer_script_matches_hand_written_hook_wiring(): void
    {
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('git config core.hooksPath .githooks', true));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('git config --local core.hooksPath .vite-hooks/_', true));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('git -c core.hooksPath=hooks status', true));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('bun scripts/verify-git-hooks.ts', true));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('node scripts/install_git_hooks.js', true));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('sh ./githooks/setup.sh', true));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('git describe --tags --always > VERSION', true));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('bun run generate:cn && bun run content', true));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('node scripts/digit-hooks.js', true));
    }

    /** saasyland: only the hook check goes; the Vite+ config and the content steps around it still run. */
    public function test_a_hand_written_hook_check_is_cut_out_of_the_script_it_sits_in(): void
    {
        $this->assertSame(
            'vp config --no-agent && bun run generate:cn && bun run content',
            JsPackageManager::stripGitHookInstallerScript(
                'vp config --no-agent && bun scripts/verify-git-hooks.ts && bun run generate:cn && bun run content'
            )
        );
        $this->assertSame(
            'tsc -b',
            JsPackageManager::stripGitHookInstallerScript('git config core.hooksPath .githooks; tsc -b', true)
        );

        $stripped = JsPackageManager::stripGitHookInstallerScripts([
            'scripts' => ['prepare' => 'git config core.hooksPath .githooks', 'build' => 'vite build'],
        ], true);

        $this->assertArrayNotHasKey('prepare', $stripped['scripts']);
        $this->assertSame('vite build', $stripped['scripts']['build']);
    }

    public function test_strip_git_hook_installer_scripts_removes_only_matching_lifecycle_scripts(): void
    {
        $stripped = JsPackageManager::stripGitHookInstallerScripts([
            'scripts' => [
                'prepare' => 'husky install',
                'postinstall' => 'lefthook install',
                'preinstall' => 'echo hi',
                'build' => 'next build',
            ],
        ]);

        $this->assertArrayNotHasKey('prepare', $stripped['scripts']);
        $this->assertArrayNotHasKey('postinstall', $stripped['scripts']);
        $this->assertSame('echo hi', $stripped['scripts']['preinstall']);
        $this->assertSame('next build', $stripped['scripts']['build']);
    }

    /**
     * A lifecycle script that runs a repository file cannot run in the dependencies layer, where only package.json and the
     * lockfile are copied (MyTube's `"preinstall": "node ./backend/scripts/check-supported-node.cjs"`).
     */
    public function test_is_git_hook_installer_script_also_matches_a_local_script_reference(): void
    {
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('node ./backend/scripts/check-supported-node.cjs'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('ts-node server/app.ts'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('bash scripts/setup.sh'));
        $this->assertTrue(JsPackageManager::isGitHookInstallerScript('node scripts/a.cjs && node -e "x"'));
    }

    /**
     * An inline `node -e` has no file to miss, and a `node_modules/` path is
     * installed by the time the script runs — stripping either would break a
     * package that builds itself on install.
     */
    public function test_an_inline_or_installed_script_is_not_a_local_reference(): void
    {
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('node -e "console.log(1)"'));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('node node_modules/.bin/foo.js'));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('prisma generate'));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript('./backend/scripts/x.cjs'));
        $this->assertFalse(JsPackageManager::isGitHookInstallerScript(''));
    }

    public function test_strip_git_hook_installer_scripts_is_a_no_op_without_scripts(): void
    {
        $this->assertSame([], JsPackageManager::stripGitHookInstallerScripts([]));
    }

    /**
     * Only the hook installers go: marumie generates its Prisma client in the same postinstall that
     * installs the hooks, and dropping the whole script left `next build` type-checking an un-generated
     * `@prisma/client`.
     */
    public function test_a_lifecycle_script_keeps_the_commands_that_are_not_git_hooks(): void
    {
        $this->assertSame(
            'prisma generate',
            JsPackageManager::stripGitHookInstallerScript('prisma generate && npx simple-git-hooks')
        );
        $this->assertSame(
            'echo a && echo b',
            JsPackageManager::stripGitHookInstallerScript("echo a\nhusky\n; echo b")
        );
        $this->assertSame(
            'node scripts/setup.cjs',
            JsPackageManager::stripGitHookInstallerScript('lefthook install && node scripts/setup.cjs', true)
        );
        $this->assertNull(JsPackageManager::stripGitHookInstallerScript('husky && npx simple-git-hooks'));
        $this->assertNull(JsPackageManager::stripGitHookInstallerScript(''));
        // A `||` segment cannot be cut without changing what the shell does, so it goes whole.
        $this->assertNull(JsPackageManager::stripGitHookInstallerScript('echo a || husky install'));
        // Without the source, a repository file in the remainder still cannot run.
        $this->assertNull(JsPackageManager::stripGitHookInstallerScript('husky install && node scripts/x.cjs'));
    }

    public function test_strip_keeps_the_rest_of_a_mixed_lifecycle_script(): void
    {
        $stripped = JsPackageManager::stripGitHookInstallerScripts([
            'scripts' => [
                'postinstall' => 'prisma generate && npx simple-git-hooks',
                'prepare' => 'husky install',
                'preinstall' => 'echo hi',
            ],
        ]);

        $this->assertSame('prisma generate', $stripped['scripts']['postinstall']);
        $this->assertArrayNotHasKey('prepare', $stripped['scripts']);
        $this->assertSame('echo hi', $stripped['scripts']['preinstall']);
    }

    public function test_dockerfile_strip_git_hook_scripts_command_uses_bun_or_node_runner(): void
    {
        // The runner is still the project's own, but the step is bounded
        // and allowed to fail: `bun -e` hangs on this script, and an
        // unbounded RUN that spins pins a core on the host indefinitely.
        $this->assertStringContainsString(' bun -e ', JsPackageManager::dockerfileStripGitHookScriptsCommand('bun'));
        $this->assertStringContainsString(' node -e ', JsPackageManager::dockerfileStripGitHookScriptsCommand('npm'));
        $this->assertStringContainsString(' node -e ', JsPackageManager::dockerfileStripGitHookScriptsCommand('pnpm'));
        $this->assertStringContainsString('lefthook', JsPackageManager::dockerfileStripGitHookScriptsCommand('bun'));
        $this->assertStringStartsWith('timeout ', JsPackageManager::dockerfileStripGitHookScriptsCommand('bun'));
    }

    public function test_dockerfile_strip_git_hook_scripts_command_writes_only_when_a_script_went(): void
    {
        $command = JsPackageManager::dockerfileStripGitHookScriptsCommand('npm');

        $this->assertStringContainsString('let removed=false;', $command);
        $this->assertStringContainsString('removed=true;}', $command);
        $this->assertStringContainsString('if(removed)fs.writeFileSync("package.json",JSON.stringify(p));', $command);
        $this->assertStringNotContainsString('}fs.writeFileSync("package.json"', $command);
    }

    public function test_is_js_workspace_detects_array_string_and_pnpm_workspace_file(): void
    {
        $this->assertTrue(JsPackageManager::isJsWorkspace(['workspaces' => ['packages/*']]));
        $this->assertTrue(JsPackageManager::isJsWorkspace(['workspaces' => 'packages/*']));
        $this->assertFalse(JsPackageManager::isJsWorkspace(['workspaces' => []]));
        $this->assertFalse(JsPackageManager::isJsWorkspace(['workspaces' => '']));
        $this->assertFalse(JsPackageManager::isJsWorkspace([]));
        $this->assertTrue(JsPackageManager::isJsWorkspace([], ['pnpm-workspace.yaml' => true]));
    }

    public function test_declares_patched_dependencies_reads_every_spelling(): void
    {
        $this->assertTrue(JsPackageManager::declaresPatchedDependencies([
            'patchedDependencies' => ['evalite@1.0.0-beta.16' => 'patches/evalite@1.0.0-beta.16.patch'],
        ]));
        $this->assertTrue(JsPackageManager::declaresPatchedDependencies([
            'pnpm' => ['patchedDependencies' => ['foo@1.0.0' => 'patches/foo.patch']],
        ]));
        $this->assertTrue(JsPackageManager::declaresPatchedDependencies([
            'dependencies' => ['foo' => 'patch:foo@npm%3A1.0.0#./patches/foo.patch'],
        ]));
        $this->assertFalse(JsPackageManager::declaresPatchedDependencies(['patchedDependencies' => []]));
        $this->assertFalse(JsPackageManager::declaresPatchedDependencies(['pnpm' => ['patchedDependencies' => []]]));
        $this->assertFalse(JsPackageManager::declaresPatchedDependencies(['dependencies' => ['react' => '^18.3.1']]));
        $this->assertFalse(JsPackageManager::declaresPatchedDependencies([]));
    }

    public function test_declares_local_dependencies_reads_every_spelling(): void
    {
        $this->assertTrue(JsPackageManager::declaresLocalDependencies([
            'dependencies' => ['schway' => 'file:vendor/schway-1.0.0-rc.2-39194f7.tgz'],
        ]));
        $this->assertTrue(JsPackageManager::declaresLocalDependencies([
            'devDependencies' => ['ui' => 'link:../ui'],
        ]));
        $this->assertTrue(JsPackageManager::declaresLocalDependencies([
            'dependencies' => ['lib' => './packages/lib'],
        ]));
        $this->assertTrue(JsPackageManager::declaresLocalDependencies([
            'pnpm' => ['overrides' => ['lib' => 'file:vendor/lib.tgz']],
        ]));
        $this->assertFalse(JsPackageManager::declaresLocalDependencies([
            'dependencies' => ['react' => '^18.3.1', 'tarball' => 'https://example.com/pkg-1.0.0.tgz'],
        ]));
        $this->assertFalse(JsPackageManager::declaresLocalDependencies([
            'dependencies' => ['app' => 'workspace:*'],
        ]));
        $this->assertFalse(JsPackageManager::declaresLocalDependencies([]));
    }

    public function test_has_script_requires_a_non_empty_string(): void
    {
        $this->assertTrue(JsPackageManager::hasScript(['build' => 'vite build'], 'build'));
        $this->assertFalse(JsPackageManager::hasScript(['build' => ''], 'build'));
        $this->assertFalse(JsPackageManager::hasScript(['build' => '   '], 'build'));
        $this->assertFalse(JsPackageManager::hasScript([], 'build'));
    }

    public function test_resolve_lifecycle_command_prefers_workspace_slug_script(): void
    {
        $command = JsPackageManager::resolveLifecycleCommand(
            'npm',
            ['build' => 'turbo build', 'build:storefront' => 'turbo build --filter=storefront'],
            'build',
            ['workspace_slug' => 'storefront', 'workspace_package' => 'storefront']
        );

        $this->assertSame('npm run build:storefront', $command);
    }

    public function test_resolve_lifecycle_command_injects_turbo_filter_when_bare_and_falls_back_to_default(): void
    {
        $filtered = JsPackageManager::resolveLifecycleCommand(
            'pnpm',
            ['build' => 'turbo build'],
            'build',
            ['workspace_package' => 'storefront']
        );
        $this->assertSame('pnpm exec turbo build --filter=storefront...', $filtered);

        $fallback = JsPackageManager::resolveLifecycleCommand(
            'npm',
            [],
            'build',
            ['default_build' => 'npx vite build']
        );
        $this->assertSame('npx vite build', $fallback);

        $noDefault = JsPackageManager::resolveLifecycleCommand('npm', [], 'build', []);
        $this->assertSame('', $noDefault);
    }

    public function test_resolve_lifecycle_command_runs_a_framework_default_inside_the_workspace(): void
    {
        // `npx next build` at a pnpm workspace root finds no next.
        $partial = [
            'default_build' => 'npx next build',
            'default_start' => 'npx next start -H ' . TestNetwork::ANY . ' -p 3000',
            'workspace_relative' => 'apps/nextjs-app',
            'workspace_slug' => 'nextjs-app',
        ];

        $this->assertSame(
            "cd 'apps/nextjs-app' && npx next build",
            JsPackageManager::resolveLifecycleCommand('pnpm', [], 'build', $partial)
        );
        $this->assertSame(
            "cd 'apps/nextjs-app' && npx next start -H " . TestNetwork::ANY . " -p 3000",
            JsPackageManager::resolveLifecycleCommand('pnpm', [], 'start', $partial)
        );
        // The root's own script still runs at the root.
        $this->assertSame(
            'pnpm run build',
            JsPackageManager::resolveLifecycleCommand('pnpm', ['build' => 'turbo run build --filter=web'], 'build', $partial)
        );
    }

    public function test_resolve_lifecycle_command_leaves_already_filtered_turbo_script_untouched(): void
    {
        $command = JsPackageManager::resolveLifecycleCommand(
            'npm',
            ['build' => 'turbo build --filter=storefront...'],
            'build',
            ['workspace_package' => 'storefront']
        );

        $this->assertSame('npm run build', $command);
    }

    public function test_turbo_needs_package_filter_detects_bare_turbo_without_filter_or_scope(): void
    {
        $this->assertTrue(JsPackageManager::turboNeedsPackageFilter('turbo build'));
        $this->assertFalse(JsPackageManager::turboNeedsPackageFilter('turbo build --filter=web'));
        $this->assertFalse(JsPackageManager::turboNeedsPackageFilter('turbo build --scope=web'));
        $this->assertFalse(JsPackageManager::turboNeedsPackageFilter('vite build'));
    }

    public function test_turbo_filtered_command_preserves_dotenv_prefix_and_picks_runner_per_pm(): void
    {
        $this->assertSame(
            'npx turbo build --filter=web...',
            JsPackageManager::turboFilteredCommand('npm', 'build', 'web', 'turbo build')
        );
        $this->assertSame(
            'node_modules/.bin/dotenv -c npx turbo build --filter=web...',
            JsPackageManager::turboFilteredCommand('npm', 'build', 'web', 'dotenv -c turbo build')
        );
        $this->assertSame(
            'bunx turbo run start --filter=web...',
            JsPackageManager::turboFilteredCommand('bun', 'start', 'web', 'turbo start')
        );
        $this->assertSame(
            'pnpm exec turbo build --filter=web...',
            JsPackageManager::turboFilteredCommand('pnpm', 'build', 'web', 'turbo build')
        );
        $this->assertSame(
            'yarn exec turbo build --filter=web...',
            JsPackageManager::turboFilteredCommand('yarn', 'build', 'web', 'turbo build')
        );
    }

    /**
     * github.com/bountydotnew/bounty.new: the root `build` is `dotenv -- turbo build`, and the filtered command runs in a plain
     * shell, where node_modules/.bin is not on PATH. A bare `dotenv` failed with `sh: 1: dotenv: not found` (exit 127).
     */
    public function test_turbo_filtered_command_calls_the_dotenv_wrapper_from_the_projects_own_bin(): void
    {
        $this->assertSame(
            'node_modules/.bin/dotenv -- bunx turbo build --filter=web...',
            JsPackageManager::turboFilteredCommand('bun', 'build', 'web', 'dotenv -- turbo build')
        );
        $this->assertSame(
            'node_modules/.bin/dotenv -- pnpm exec turbo run build --filter=web...',
            JsPackageManager::turboFilteredCommand('pnpm', 'build', 'web', 'dotenv -- turbo run build')
        );
    }

    /**
     * Firefly III's shape: the root has no `build`, only `resources/assets/v1` and `resources/assets/v2`, and only v2 builds.
     * Without a target no frontend is compiled and every Blade `@vite` answers 500.
     */
    public function test_build_target_finds_the_workspace_that_declares_a_build(): void
    {
        $root = ['workspaces' => ['resources/assets/v1', 'resources/assets/v2']];
        $packages = [
            'resources/assets/v1' => ['scripts' => ['production' => 'mix --production']],
            'resources/assets/v2' => ['scripts' => ['build' => 'vite build --emptyOutDir']],
        ];

        $this->assertSame(
            ['workspace' => 'resources/assets/v2', 'script' => 'build'],
            JsPackageManager::buildTarget($root, static fn (string $path): ?array => $packages[$path] ?? null)
        );
    }

    /**
     * A root script is the repository's own answer and outranks anything a
     * workspace declares, whatever the order.
     */
    public function test_build_target_prefers_the_root_script(): void
    {
        $root = [
            'scripts' => ['build' => 'npm run build --workspaces'],
            'workspaces' => ['apps/web'],
        ];

        $this->assertSame(
            ['workspace' => '', 'script' => 'build'],
            JsPackageManager::buildTarget($root, static fn (string $path): ?array => ['scripts' => ['build' => 'vite build']])
        );
    }

    public function test_build_target_is_null_when_nobody_builds(): void
    {
        $root = ['workspaces' => ['apps/api']];

        $this->assertNull(
            JsPackageManager::buildTarget($root, static fn (string $path): ?array => ['scripts' => ['test' => 'jest']])
        );
        $this->assertNull(JsPackageManager::buildTarget([], static fn (string $path): ?array => null));
        // A root `build` that is blank or not a string is not a build, the
        // same rule hasScript() applies everywhere else.
        $this->assertNull(JsPackageManager::buildTarget(
            ['scripts' => ['build' => '']],
            static fn (string $path): ?array => null
        ));
    }

    /** npm's other shape: an object with a `packages` key. */
    public function test_build_target_reads_the_object_form_of_workspaces(): void
    {
        $root = ['workspaces' => ['packages' => ['web']]];

        $this->assertSame(
            ['workspace' => 'web', 'script' => 'build'],
            JsPackageManager::buildTarget($root, static fn (string $path): ?array => ['scripts' => ['build' => 'vite build']])
        );
    }

    /**
     * These paths become the directory a shell command runs in, so an escape
     * is dropped rather than followed -- and a glob names no directory any
     * reader can open, so it is left unresolved rather than guessed at.
     */
    public function test_workspaces_keeps_only_paths_inside_the_repository(): void
    {
        $this->assertSame(
            ['apps/web', 'glob/*'],
            JsPackageManager::workspaces(['workspaces' => [
                '/etc',
                '../../outside',
                'apps/../web/../../x',
                'apps/web/',
                'glob/*',
                42,
            ]])
        );
        $this->assertSame([], JsPackageManager::workspaces(['workspaces' => 'resources/assets/v2']));
        $this->assertSame([], JsPackageManager::workspaces([]));
    }

    public function test_in_workspace_escapes_the_path(): void
    {
        $this->assertSame(
            "cd 'resources/assets/v2' && npm run build",
            JsPackageManager::inWorkspace('npm run build', 'resources/assets/v2')
        );
    }

    public function test_scripts_calling_php_are_found_through_the_scripts_they_run(): void
    {
        $selfoss = ['scripts' => [
            'postinstall' => 'npm run install-dependencies',
            'install-dependencies' => 'npm run install-dependencies:client && npm run install-dependencies:server',
            'install-dependencies:client' => 'npm ci --include=dev --prefix client/',
            'install-dependencies:server' => 'composer install',
        ]];
        $this->assertTrue(JsPackageManager::scriptsCallPhp($selfoss, 'npm run build'));
        $this->assertTrue(JsPackageManager::scriptsCallPhp(
            ['scripts' => ['build' => 'yarn assets', 'preassets' => 'php artisan ziggy:generate']],
            'yarn run build'
        ));
        $this->assertTrue(JsPackageManager::scriptsCallPhp([], 'php bin/console assets:install && npm run build'));

        $this->assertFalse(JsPackageManager::scriptsCallPhp(['scripts' => ['build' => 'vite build']], 'npm run build'));
        // A path or a package name containing the word is not a call.
        $this->assertFalse(JsPackageManager::scriptsCallPhp(
            ['scripts' => ['postinstall' => 'node scripts/composer-check.js', 'build' => 'php-parser-cli']],
            'npm run build'
        ));
        // A script naming itself does not loop.
        $this->assertFalse(JsPackageManager::scriptsCallPhp(['scripts' => ['build' => 'npm run build']], 'npm run build'));
    }

    public function test_a_task_runner_config_or_a_workspace_hook_calling_php_is_found(): void
    {
        $files = [
            // opensourcepos/opensourcepos gulpfile.js, trimmed.
            'gulpfile.js' => "gulp.task('update-licenses', function () {\n"
                . "    return run_completion(run('composer licenses --format=json --no-dev > public/license/composer.LICENSES').exec());\n});\n",
            'Gruntfile.js' => "grunt.initConfig({ shell: { lint: { command: 'php vendor/bin/phpcs' } } });\n",
            'packages/php/blueprint/package.json' => '{"scripts":{"postinstall":"XDEBUG_MODE=off composer install --quiet"}}',
        ];
        $read = static fn (string $file): ?string => $files[$file] ?? null;

        $this->assertTrue(JsPackageManager::scriptsCallPhp(['scripts' => ['build' => 'gulp default']], 'npm run build', $read));
        $this->assertTrue(JsPackageManager::scriptsCallPhp(['scripts' => ['build' => 'npx grunt dist']], 'npm run build', $read));
        $this->assertTrue(JsPackageManager::scriptsCallPhp(
            ['workspaces' => ['packages/php/blueprint'], 'scripts' => ['build' => 'vite build']],
            'npm run build',
            $read
        ));

        // The build never runs gulp, so the gulpfile is not the build's.
        $this->assertFalse(JsPackageManager::scriptsCallPhp(['scripts' => ['build' => 'vite build']], 'npm run build', $read));
        $this->assertFalse(JsPackageManager::scriptsCallPhp(
            ['scripts' => ['build' => 'gulp default']],
            'npm run build',
            static fn (string $file): ?string => $file === 'gulpfile.js' ? "const php = require('gulp-php-minify');\ngulp.task('default', () => gulp.src('src/*.js'));\n" : null
        ));
        // Without a reader only package.json is read, as before.
        $this->assertFalse(JsPackageManager::scriptsCallPhp(['scripts' => ['build' => 'gulp default']], 'npm run build'));
    }

    public function test_yarn_berry_defaults_to_plug_n_play(): void
    {
        $berryLock = "__metadata:\n  version: 8\n";

        // secretsanta: packageManager yarn@4.5.1 and no .yarnrc.yml.
        $this->assertTrue(JsPackageManager::isYarnPnp(['packageManager' => 'yarn@4.5.1'], null, $berryLock));
        $this->assertTrue(JsPackageManager::isYarnPnp([], null, $berryLock));
        $this->assertTrue(JsPackageManager::isYarnPnp([], "nodeLinker: pnp\n", "# yarn lockfile v1\n"));

        $this->assertFalse(JsPackageManager::isYarnPnp([], "nodeLinker: node-modules\n", $berryLock));
        $this->assertFalse(JsPackageManager::isYarnPnp([], "nodeLinker: 'pnpm'\n", $berryLock));
        $this->assertFalse(JsPackageManager::isYarnPnp([], null, "# yarn lockfile v1\n"));
        $this->assertFalse(JsPackageManager::isYarnPnp(['packageManager' => 'yarn@1.22.22'], null, $berryLock));
        $this->assertFalse(JsPackageManager::isYarnPnp(['packageManager' => 'pnpm@9.0.0'], null, $berryLock));
        $this->assertFalse(JsPackageManager::isYarnPnp([], null, null));
    }
}
