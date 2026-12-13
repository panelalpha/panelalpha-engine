<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\StaleLockfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StaleLockfileTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function refusals(): array
    {
        return [
            'npm ci' => ['npm error `npm ci` can only install packages when your package.json and package-lock.json or npm-shrinkwrap.json are in sync. Please update your lock file with `npm install` before continuing.'],
            'pnpm outdated' => [' ERR_PNPM_OUTDATED_LOCKFILE  Cannot install with "frozen-lockfile" because pnpm-lock.yaml is not up to date with <ROOT>/package.json'],
            'pnpm config' => [' ERR_PNPM_LOCKFILE_CONFIG_MISMATCH  Cannot proceed with the frozen installation. The current "overrides" configuration doesn\'t match'],
            'yarn 1' => ['error Your lockfile needs to be updated, but yarn was run with `--frozen-lockfile`.'],
            'yarn berry' => ['➤ YN0028: │ The lockfile would have been modified by this install, which is explicitly forbidden.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_lockfile_refusal_is_recognised(string $failure): void
    {
        $this->assertTrue(StaleLockfile::refusedBy($failure));
    }

    public function test_other_install_failures_are_not(): void
    {
        $this->assertFalse(StaleLockfile::refusedBy('npm error code ETARGET npm error notarget No matching version found for oracle-redis@^1.0.0.'));
        $this->assertFalse(StaleLockfile::refusedBy(' ERR_PNPM_IGNORED_BUILDS  Ignored build scripts: esbuild@0.27.4'));
    }

    public function test_npm_ci_becomes_npm_install_keeping_the_install_environment(): void
    {
        $install = JsPackageManager::installCommand('npm', ['package-lock.json' => true]);

        $this->assertSame('HUSKY=0 LEFTHOOK=0 CI=1 npm install --no-audit --no-fund', StaleLockfile::unfrozen($install));
    }

    public function test_pnpm_is_told_not_to_freeze_and_its_corepack_steps_stay(): void
    {
        $corepack = 'HUSKY=0 LEFTHOOK=0 CI=1 '.JsPackageManager::ENSURE_COREPACK.' && corepack enable && corepack prepare pnpm@10 --activate && ';

        $this->assertSame(
            $corepack.'pnpm install --no-frozen-lockfile --dangerously-allow-all-builds',
            StaleLockfile::unfrozen($corepack.'pnpm install --frozen-lockfile --dangerously-allow-all-builds')
        );
    }

    public function test_yarn_drops_its_freeze(): void
    {
        $corepack = JsPackageManager::ENSURE_COREPACK.' && corepack enable && ';

        $this->assertSame($corepack.'yarn install --ignore-engines', StaleLockfile::unfrozen($corepack.'yarn install --frozen-lockfile --ignore-engines'));
        $this->assertSame($corepack.'yarn install --no-immutable', StaleLockfile::unfrozen($corepack.'yarn install --immutable'));
    }

    /** secretsanta's recipe sets Yarn's linker on its own install line. */
    public function test_the_installs_own_environment_stays_in_front_of_it(): void
    {
        $this->assertSame(
            'YARN_NODE_LINKER=node-modules yarn install --no-immutable',
            StaleLockfile::unfrozen('YARN_NODE_LINKER=node-modules yarn install --immutable')
        );
    }

    public function test_an_install_that_is_not_frozen_has_no_unfrozen_form(): void
    {
        $this->assertNull(StaleLockfile::unfrozen('HUSKY=0 LEFTHOOK=0 CI=1 npm install --no-audit --no-fund'));
        $this->assertNull(StaleLockfile::unfrozen('HUSKY=0 LEFTHOOK=0 CI=1 bun install'));
        $this->assertNull(StaleLockfile::unfrozen(''));
    }

    /** Each frozen step is unfrozen on its own; one whose unfrozen form holds a quote stays as it was. */
    public function test_each_frozen_step_of_several_is_unfrozen_and_a_quoted_one_is_left(): void
    {
        $this->assertSame('npm install && cd web && npm install', StaleLockfile::unfrozen('npm ci && cd web && npm ci'));
        $this->assertSame("npm install && npm ci --registry='https://r.example'", StaleLockfile::unfrozen("npm ci && npm ci --registry='https://r.example'"));
        $this->assertNull(StaleLockfile::unfrozen("npm ci --registry='https://registry.example'"));
        $this->assertNull(StaleLockfile::unfrozen('npm install && cd web && npm run setup'));
    }

    public function test_the_host_build_keeps_the_lockfiles_of_each_unfrozen_step(): void
    {
        $install = JsPackageManager::installCommand('npm', ['package-lock.json' => true]).' && cd web && YARN_NODE_LINKER=node-modules yarn install --immutable';

        $script = (string) StaleLockfile::unfrozenScript($install);

        $this->assertSame(
            'HUSKY=0 LEFTHOOK=0 CI=1 '.self::keepingLockfiles('npm install --no-audit --no-fund')
                .' && cd web && YARN_NODE_LINKER=node-modules '.self::keepingLockfiles('yarn install --no-immutable'),
            $script
        );
    }

    public function test_a_corepack_install_keeps_its_provisioning_and_the_lockfiles_of_its_install(): void
    {
        $install = JsPackageManager::installCommand('pnpm', ['pnpm-lock.yaml' => true], ['packageManager' => 'pnpm@9.15.0']);

        $script = (string) StaleLockfile::unfrozenScript($install);

        $this->assertStringContainsString('corepack prepare pnpm@9.15.0 --activate && ', $script);
        $this->assertStringEndsWith(' && '.self::keepingLockfiles('pnpm install --no-frozen-lockfile'), $script);
    }

    public function test_an_install_that_is_not_frozen_has_no_unfrozen_script(): void
    {
        $this->assertNull(StaleLockfile::unfrozenScript('npm install'));
    }

    private static function keepingLockfiles(string $install): string
    {
        $files = 'package-lock.json npm-shrinkwrap.json pnpm-lock.yaml yarn.lock';

        return "sh -c 'for f in {$files}; do if [ -f \"\$f\" ]; then cp \"\$f\" \"/tmp/pa-lock.\$f\"; fi; done; {$install}; s=\$?; "
            ."for f in {$files}; do if [ -f \"/tmp/pa-lock.\$f\" ]; then cp \"/tmp/pa-lock.\$f\" \"\$f\"; fi; done; exit \$s'";
    }
}
