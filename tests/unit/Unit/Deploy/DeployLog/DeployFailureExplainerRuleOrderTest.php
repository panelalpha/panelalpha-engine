<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use PHPUnit\Framework\TestCase;

/**
 * The rule table's order is behaviour: the first rule that matches names the failure. These pin the order and the
 * branches of a few rules no other test reaches.
 */
class DeployFailureExplainerRuleOrderTest extends TestCase
{
    public function test_rules_are_tried_in_this_order(): void
    {
        $this->assertSame([
            'archive-refused',
            'checkout-refused',
            'host-namespaces-unavailable',
            'disk-limit-reached',
            'build-stalled',
            'clone-timed-out',
            'submodule-fetch-failed',
            'build-timed-out',
            'step-timed-out',
            'dependency-failed',
            'new-version-empty-page',
            'port-held-in-account',
            'archive-unreadable',
            'archive-empty',
            'sysbox-not-running',
            'sysbox-fs-connection-lost',
            'sysbox-fuse-mount-refused',
            'go-toolchain-too-old',
            'java-release-too-new',
            'gradle-toolchain-missing',
            'android-sdk-missing',
            'java-project-build-failed',
            'dotnet-windows-only',
            'rust-build-tool-missing',
            'native-build-needs-cargo',
            'native-build-needs-node',
            'rust-build-script-desktop-toolkit',
            'native-library-headers-missing',
            'build-image-missing-library',
            'php-version-mismatch',
            'php-extension-missing',
            'composer-package-not-found',
            'composer-unresolvable',
            'node-engine-mismatch',
            'disk-full',
            'account-quota-full',
            'owner-id-out-of-range',
            'java-heap-space',
            'node-heap-space',
            'server-out-of-memory',
            'out-of-memory',
            'java-plugin-goal-failed',
            'java-license-check-failed',
            'native-build-interrupted',
            'rust-build-script-boringssl-prefix',
            'rust-build-script-system-library',
            'rust-build-script-pyo3-config-missing',
            'rust-build-script-frontend-not-built',
            'rust-build-script-tool-not-found',
            'rust-build-script-failed',
            'rust-link-system-library',
            'rust-manifest-target-missing',
            'rust-compile-failed',
            'registry-rate-limited',
            'layer-digest-mismatch',
            'image-reference-invalid',
            'build-dns-unavailable',
            'compose-image-unusable',
            'compose-build-outside-project',
            'bind-file-missing',
            'container-entrypoint-missing',
            'container-command-missing',
            'container-entrypoint-not-executable',
            'container-start-failed',
            'stage-mount-refused',
            'build-daemon-fault',
            'build-daemon-lost',
            'build-arg-unset',
            'base-image-unauthorized',
            'base-image-rebuild-failed',
            'base-image-not-found',
            'base-image-unavailable',
            'github-rate-limited',
            'package-archive-gone',
            'apt-mirror-unreachable',
            'apt-package-not-in-release',
            'native-build-headers-download-failed',
            'google-fonts-download-failed',
            'dependency-download-failed',
            'package-registry-auth-required',
            'undeclared-package-import',
            'webpack4-openssl-unsupported',
            'vite-plus-core-mismatch',
            'bun-native-addon-failed',
            'native-build-toolchain-missing',
            'vite-unresolved-import',
            'vite-unloadable-dependency',
            'build-env-missing',
            'missing-embedded-assets',
            'go-cgo-required',
            'go-package-excluded',
            'go-module-needs-git',
            'go-entrypoint-not-found',
            'bind-source-missing',
            'compose-required-variable',
            'compose-port-invalid',
            'env-validation-failed',
            'database-auth-failed',
            'missing-build-script',
            'angular-project-ambiguous',
            'npm-lockfile-out-of-sync',
            'npm-dependency-tree-crash',
            'pnpm-build-scripts-not-approved',
            'dependency-conflict',
            'static-build-several-sites',
            'git-repository-missing',
            'git-binary-missing',
            'build-command-missing',
            'install-script-tool-missing',
            'prepare-script-failed',
            'git-exec-failed',
            'bun-lockfile-outdated',
            'bun-lockfile-frozen',
            'bun-frozen-install-failed',
            'missing-package-at-runtime',
            'dependency-version-arg-unset',
            'dependency-local-version',
            'dependency-windows-only',
            'dependency-not-found',
            'python-non-package-poetry',
            'python-build-backend-unavailable',
            'python-sdist-setuptools-api-removed',
            'python-poetry-readme-missing',
            'python-dependency-resolution-exhausted',
            'dockerfile-no-from',
            'yarn-1-workspace-protocol',
            'install-error-line',
            'repo-connection-cut',
            'repo-read-interrupted',
            'repo-auth-failed',
            'repo-not-found',
            'repo-ref-not-commit',
            'build-arg-guard-unset',
            'release-missing-rails-master-key',
            'release-database-host-unresolved',
            'release-database-url-invalid',
            'release-database-not-configured',
            'release-bundler-missing-gems',
            'release-command-failed',
            'build-context-missing',
            'ruby-gem-not-loaded',
            'build-step-failed',
        ], DeployFailureExplainer::ruleIds());
    }

    public function test_a_pull_refused_without_a_login_hint_is_a_private_base_image(): void
    {
        $this->assertSame([
            'rule' => 'base-image-unavailable',
            'message' => 'The base image acme/widget could not be downloaded: its registry refused access, so it is private '
                .'or needs credentials this server does not have.',
        ], DeployFailureExplainer::match("#5 ERROR: pull access denied for acme/widget\n"));
    }

    public function test_a_registry_error_of_no_known_kind_names_every_possibility(): void
    {
        $this->assertSame([
            'rule' => 'base-image-unavailable',
            'message' => 'The base image foo:1 could not be downloaded — it may not exist, may be private, or its registry '
                .'may be unreachable from here.',
        ], DeployFailureExplainer::match("failed to resolve source metadata for docker.io/library/foo:1: something odd happened\n"));
    }

    public function test_a_missing_linker_without_fuse_ld_names_the_configured_one(): void
    {
        $this->assertSame([
            'rule' => 'rust-build-tool-missing',
            'message' => 'The Rust build needs the linker the project selects in .cargo/config.toml and the build image '
                .'does not have it. The full output is in the deploy log.',
        ], DeployFailureExplainer::match("error: linking with `cc` failed\ncollect2: fatal error: cannot find 'ld'\n"));
    }

    public function test_a_bare_killed_line_is_the_host_build_running_out_of_memory(): void
    {
        $this->assertSame([
            'rule' => 'out-of-memory',
            'message' => 'The build ran out of memory in the engine\'s build container, which is sized for the server '
                .'(DEPLOY_BUILD_MEMORY, 8 GB or half its RAM by default), not by the plan. Raising the project\'s '
                .'memory limit does not change it. The full build output is in the deploy log.',
        ], DeployFailureExplainer::match("npm run build\nKilled\n"));
    }

    /**
     * github.com/cloudfoundry/stratos: the bun image has no npm, and the project's own preinstall calls it. Reported as
     * "the project's dependencies conflict with each other", every such repository landed in the dependency-conflict
     * problem group.
     */
    public function test_an_install_script_calling_a_command_the_image_lacks_names_it(): void
    {
        $output = "bun install v1.4.5\n[ensure-devkit] Installing devkit dependencies...\n$ bun build/ensure-devkit.cjs\n"
            ."/bin/sh: 1: npm: not found\n❌ Failed to build devkit: Command failed: npm ci\n"
            ."error: preinstall script from \"stratos\" exited with 1\n";

        $this->assertSame([
            'rule' => 'install-script-tool-missing',
            'message' => 'The project\'s own "preinstall" script failed during install: it runs the npm command, which this '
                .'build image does not provide. PanelAlpha builds the project with Node and the package manager its lockfile '
                .'names, in a stock image without another language\'s toolchain, so this step belongs in the repository\'s own '
                .'Dockerfile (or an image named in panelalpha.yaml) that carries it.',
        ], DeployFailureExplainer::match($output));
    }

    /** github.com/s4wave/spacewave: the prepare script spawns `go`, which reports the missing executable as a null status. */
    public function test_a_prepare_script_spawning_a_tool_that_does_not_exist_names_the_command(): void
    {
        $output = "$ bun scripts/prepare.ts\n19 |   const result = spawnSync(command, args, {\n"
            ."error: go mod vendor exited null\nat run (/app/scripts/prepare.ts:24:15)\n"
            ."error: prepare script from \"spacewave\" exited with 1\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('install-script-tool-missing', $match['rule']);
        $this->assertStringContainsString('it runs `go mod vendor`, which this build image does not provide', $match['message']);
    }

    /** A hook that failed on its own work, with no missing command in the output, keeps the plain sentence. */
    public function test_an_install_script_failing_without_a_missing_command_stays_prepare_script_failed(): void
    {
        $this->assertSame([
            'rule' => 'prepare-script-failed',
            'message' => 'A package.json "prepare" script failed during install. A build has no git repository and '
                .'may have no git binary, so a script wiring or checking git hooks (husky, lefthook, '
                .'`git config core.hooksPath`) cannot run there.',
        ], DeployFailureExplainer::match("error: prepare script from \"site\" exited with 1\n"));
    }

    public function test_a_one_shot_that_exited_zero_is_no_failure(): void
    {
        $this->assertNull(DeployFailureExplainer::match("container app-init-1 exited (0)\n"));
    }

    public function test_an_out_of_sync_lockfile_without_npm_detail_says_so_plainly(): void
    {
        $this->assertSame([
            'rule' => 'npm-lockfile-out-of-sync',
            'message' => 'The project\'s package-lock.json does not match its package.json, and `npm ci` installs only '
                .'from a lockfile that does. Regenerate it with `npm install` and commit it.',
        ], DeployFailureExplainer::match(
            "npm error `npm ci` can only install packages when your package.json and package-lock.json are in sync.\n"
        ));
    }
}
