<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Platform\DockerfileBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

class DeployFailureExplainerTest extends TestCase
{
    private const BUILDKIT_GIT_WARNING = 'WARNING: current commit information was not captured by the build: '
        . 'git was not found in the system: exec: "git": executable file not found in $PATH';

    /** The failure that made github.com/henrygd/beszel fail: the engine chose this build image, so there is no FROM line to point at. */
    public function test_explains_a_too_old_go_toolchain(): void
    {
        $output = <<<'OUT'
#9 1.267 Executing busybox-1.37.0-r30.trigger
#9 1.274 OK: 20.4 MiB in 29 packages
#9 1.345 go: go.mod requires go >= 1.26.6 (running go 1.24.13; GOTOOLCHAIN=local)
#9 ERROR: process "/bin/sh -c apk add --no-cache git && go build -o app ." did not complete successfully: exit code: 1
OUT;

        $this->assertSame(
            'This project needs Go 1.26.6, but it was built with Go 1.24.13.',
            DeployFailureExplainer::explain($output)
        );
    }

    /**
     * github.com/VaalaCat/frp-panel deploys Dockerfile.standalone, which builds `FROM golang:1.22-alpine` for a
     * `go.mod` saying `go 1.24.0`. The engine never picked that Go: the repository's FROM line did, so the sentence
     * has to point there.
     */
    public function test_names_the_repository_dockerfile_a_dockerfile_deploy_built_go_with(): void
    {
        $output = <<<'OUT'
#19 [builder 5/9] RUN CGO_ENABLED=0 go mod download
#19 0.175 go: go.mod requires go >= 1.24.0 (running go 1.22.12; GOTOOLCHAIN=local)
#19 ERROR: process "/bin/sh -c CGO_ENABLED=0 go mod download" did not complete successfully: exit code: 1

#17 [frontend  5/21] RUN corepack enable && corepack prepare pnpm@latest-9 --activate && pnpm install
#17 CANCELED
------
 > [builder 5/9] RUN CGO_ENABLED=0 go mod download:
0.175 go: go.mod requires go >= 1.24.0 (running go 1.22.12; GOTOOLCHAIN=local)
------
Dockerfile.standalone:36
--------------------
  34 |     COPY go.mod go.sum ./
  35 |     # RUN CGO_ENABLED=0 GOPROXY=https://goproxy.cn,https://proxy.golang.org,direct go mod download
  36 | >>> RUN CGO_ENABLED=0 go mod download
  37 |     COPY . .
--------------------
ERROR: failed to build: failed to solve: process "/bin/sh -c CGO_ENABLED=0 go mod download" did not complete successfully: exit code: 1
OUT;

        $this->assertSame(
            'This project needs Go 1.24.0, but it was built with Go 1.22.12. The Go version comes from the base image '
                ."in the repository's Dockerfile.standalone: change its `FROM golang:` line to one that ships Go 1.24.0 "
                .'or newer, then deploy again. The official Go images set GOTOOLCHAIN=local, so they never download a '
                .'newer toolchain themselves.',
            DeployFailureExplainer::explain($output)
        );
    }

    /**
     * github.com/carverauto/serviceradar's compose build fails in `docker/compose/Dockerfile.log-collector`, whose
     * wait-for-port helper stage builds `FROM golang:1.25-alpine` for a `go.mod` saying `go 1.26.3`.
     */
    public function test_names_the_repository_dockerfile_a_compose_build_built_go_with(): void
    {
        $output = <<<'OUT'
#14 [waitforport-builder 5/7] RUN go mod download
#14 0.414 go: go.mod requires go >= 1.26.3 (running go 1.25.14; GOTOOLCHAIN=local)
#14 ERROR: process "/bin/sh -c go mod download" did not complete successfully: exit code: 1

#15 [builder  2/17] WORKDIR /usr/src
#15 CANCELED
------
 > [waitforport-builder 5/7] RUN go mod download:
0.414 go: go.mod requires go >= 1.26.3 (running go 1.25.14; GOTOOLCHAIN=local)
------
Dockerfile.log-collector:23
--------------------
  22 |     COPY go.mod go.sum ./
  23 | >>> RUN go mod download
--------------------
ERROR: failed to build: failed to solve: process "/bin/sh -c go mod download" did not complete successfully: exit code: 1
OUT;

        $this->assertSame(
            'This project needs Go 1.26.3, but it was built with Go 1.25.14. The Go version comes from the base image '
                ."in the repository's Dockerfile.log-collector: change its `FROM golang:` line to one that ships Go "
                .'1.26.3 or newer, then deploy again. The official Go images set GOTOOLCHAIN=local, so they never download '
                .'a newer toolchain themselves.',
            DeployFailureExplainer::explain($output)
        );
    }

    /** Haven-Ombre binds ./config.yaml, which the repository ships only as config.example.yaml. */
    public function test_names_the_bound_file_the_repository_leaves_out(): void
    {
        $output = 'Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime create '
            .'failed: runc create failed: unable to start container process: error during container init: error mounting '
            .'"/home/pvab12/project/config.yaml" to rootfs at "/app/config.yaml": mount src=/home/pvab12/project/config.yaml, '
            .'dst=/app/config.yaml, dstFd=/proc/thread-self/fd/15, flags=MS_BIND|MS_REC: not a directory: Are you trying to mount '
            .'a directory onto a file (or vice-versa)? Check if the specified host path exists and is the expected type';

        $explained = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('binds `config.yaml` onto `/app/config.yaml`', $explained);
        $this->assertStringContainsString('the repository has no `config.yaml`', $explained);
    }

    /** Fictiverse/Redream, a WinForms app, whose build step gives no reason beyond its exit code. */
    public function test_explains_a_windows_only_dotnet_project(): void
    {
        $output = <<<'OUT'
#11 1.396 /usr/share/dotnet/sdk/6.0.428/Sdks/Microsoft.NET.Sdk/targets/Microsoft.NET.Sdk.FrameworkReferenceResolution.targets(90,5): error NETSDK1100: To build a project targeting Windows on this operating system, set the EnableWindowsTargeting property to true. [/app/Redream/Redream.csproj]
#11 ERROR: process "/bin/sh -c dotnet publish -c Release -o out --nologo" did not complete successfully: exit code: 1
OUT;

        $this->assertSame([
            'rule' => 'dotnet-windows-only',
            'message' => 'Redream/Redream.csproj targets Windows (a net*-windows framework, as WinForms and WPF apps do), '
                . 'which the .NET SDK on Linux cannot build. A desktop app has no web server to run here; deploy a project '
                . 'that serves HTTP, such as an ASP.NET Core one.',
        ], DeployFailureExplainer::match($output));
    }

    public function test_prefers_the_specific_cause_over_the_generic_exit_code(): void
    {
        $output = "no space left on device\n"
            . 'failed to solve: process "/bin/sh -c npm ci" did not complete successfully: exit code: 1';

        $this->assertStringContainsString('disk space', (string) DeployFailureExplainer::explain($output));
    }

    /** Nothing ran on the host, so the project is not at fault. */
    #[DataProvider('hostNamespaceRefusalProvider')]
    public function test_a_host_namespace_refusal_names_the_server_not_the_project(string $line): void
    {
        $match = DeployFailureExplainer::match($line);

        $this->assertSame('host-namespaces-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('problem on the server, not in the project', $match['message'] ?? '');
        $this->assertStringContainsString('privileged', $match['message'] ?? '');
        $this->assertStringContainsString('pid: host', $match['message'] ?? '');
    }

    /** @return array<string, array{string}> */
    public static function hostNamespaceRefusalProvider(): array
    {
        return [
            'setns refused' => ["pa-root: cannot enter the host's namespaces: Operation not permitted"],
            'namespace unreadable' => ["pa-root: cannot enter the host's namespaces: Permission denied"],
        ];
    }

    /**
     * DeployLogger appends the ENOSPC hint only when the disk is really full,
     * so an ownership failure with the same prefix stays unexplained instead
     * of telling the customer to buy a bigger plan.
     */
    public function test_explains_a_failed_deploy_log_write_only_when_it_is_enospc(): void
    {
        $prefix = 'Could not pre-pull opensearchproject/opensearch:2: '
            . 'Could not write deploy log file: /var/www/html/storage/logs/deploy/shopware/latest.json.tmp.619284';

        $this->assertNull(DeployFailureExplainer::explain($prefix));
        $this->assertStringContainsString(
            'disk space',
            (string) DeployFailureExplainer::explain($prefix . ': no space left on device')
        );
    }

    /**
     * The same "could not read Username", told apart by whether refs were
     * listed first. Both outputs are real: a sweep clone that lost a burst of
     * requests to github.com, and a clone of a repository that is private.
     */
    public function test_an_interrupted_clone_is_not_reported_as_private(): void
    {
        $refused = "error: unable to read askpass response from '/bin/false'\n"
            . "fatal: could not read Username for 'https://github.com': terminal prompts disabled";

        $this->assertSame('repo-auth-failed', DeployFailureExplainer::match($refused)['rule'] ?? null);

        $interrupted = DeployFailureExplainer::match($refused . "\nfatal: expected flush after ref listing");
        $this->assertSame('repo-read-interrupted', $interrupted['rule'] ?? null);
        $this->assertStringNotContainsString('Check that it is public', $interrupted['message'] ?? '');
    }

    /** Curatorr (github.com/MickyGX/curatorr): GitHub reset the TLS connection. */
    public function test_a_connection_reset_is_the_network_not_the_repository(): void
    {
        $output = "Cloning into '/home/pvcpophvoy9sl1y/project'...\n"
            . "fatal: unable to access 'https://github.com/MickyGX/curatorr/': Send failure: Connection reset by peer";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('repo-connection-cut', $match['rule'] ?? null);
        $this->assertStringContainsString('not the repository', $match['message'] ?? '');
        $this->assertStringNotContainsString('Check that it is public', $match['message'] ?? '');
    }

    /**
     * github.com/git-fixtures/tags, branch tree-tag and blob-tag: the tag
     * points at a tree or a blob, and git crashes right after saying so.
     */
    #[DataProvider('refNotCommitProvider')]
    public function test_a_tag_on_a_tree_or_a_blob_is_explained(string $kind, string $object): void
    {
        $output = "Cloning into '/home/acct/.project-next-0b79dd91ff9b'...\n"
            . "error: object {$object} is a {$kind}, not a commit\n"
            . 'Segmentation fault (core dumped)';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('repo-ref-not-commit', $match['rule'] ?? null);
        $this->assertStringContainsString("points at a git {$kind}, not at a commit", $match['message'] ?? '');
        $this->assertStringContainsString('Deploy a branch, or a tag that points at a commit', $match['message'] ?? '');
    }

    /** @return array<string, array{string, string}> */
    public static function refNotCommitProvider(): array
    {
        return [
            'tree tag' => ['tree', '70846e9a10ef7b41064b40f07713d5b8b9a8fc73'],
            'blob tag' => ['blob', 'e69de29bb2d1d6434b8b29ae775ad8c2e48c5391'],
        ];
    }

    #[DataProvider('failureProvider')]
    public function test_recognises_common_failures(string $output, string $expectedFragment): void
    {
        $this->assertStringContainsString(
            $expectedFragment,
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failureProvider(): array
    {
        return [
            'out of memory' => ['runc: process exited: signal: killed, exit code: 137', 'out of memory'],
            'hub rate limit' => ['toomanyrequests: You have reached your pull rate limit', 'rate limit'],
            'missing image' => ['manifest for golang:1.99-alpine not found', 'could not be downloaded'],
            'no build script' => ['npm ERR! Missing script: "build"', 'no "build" script'],
            'dependency conflict' => ['npm ERR! code ERESOLVE', 'dependencies conflict'],
            'angular multi-project workspace' => [
                "Error: Cannot determine project for command.\n"
                . 'This is a multi-project workspace and more than one project supports this command. '
                . 'Run "ng build [project]" to execute the command for a specific project.',
                'refused to guess',
            ],
            'angular project or target' => ['Cannot determine project or target for command.', 'refused to guess'],
            'private repo' => ['fatal: could not read Username for https://github.com', 'access token'],
            // A clone of github.com/BookStackApp/BookStack.
            'interrupted clone' => [
                "Cloning into '/home/bookstackwdtu/project'...\n"
                . "error: unable to read askpass response from '/bin/false'\n"
                . "fatal: could not read Username for 'https://github.com': terminal prompts disabled\n"
                . 'fatal: expected flush after ref listing',
                'not the repository',
            ],
            // Mydia's flutter-builder stage: Flutter's own message blames the network.
            'owner id above the account range' => [
                "#23 54.46 /usr/bin/tar: gradle/wrapper/gradle-wrapper.jar: Cannot change ownership to uid 397546, gid 5000: Invalid argument\n"
                . "#23 54.49 Flutter could not download and/or extract https://storage.googleapis.com/x/gradle-wrapper.tgz. Ensure you have network connectivity\n"
                . 'failed to solve: process "/bin/sh -c flutter precache --web" did not complete successfully: exit code: 1',
                'owned by uid 397546, gid 5000',
            ],
            'layer owned above the account range' => [
                'failed to register layer: lchown /opt/app/bin: invalid argument',
                'ids 0-65535',
            ],
            'missing repo' => ['fatal: repository https://github.com/x/y not found', 'was not found'],
            'php too old' => [
                'requires php ^8.4 but your php version (8.1.2) does not satisfy',
                'needs PHP ^8.4',
            ],
            'php too old for the root' => [
                '  - Root composer.json requires php ^8.4 but your php version (8.1.2) does not satisfy that requirement.',
                'This project needs PHP ^8.4, but it was built with PHP 8.1.2.',
            ],
            'php too new for a locked package' => [
                "  - paragonie/random_compat v9.99.99 requires php ^7 -> your php version (8.3.35) does not satisfy that requirement.\n"
                . '    - ramsey/uuid 3.9.3 requires paragonie/random_compat ^1 | ^2 | 9.99.99',
                'The locked package paragonie/random_compat v9.99.99 needs PHP ^7, but the project was built with PHP 8.3.35.',
            ],
            'generic' => [
                'failed to solve: process "/bin/sh -c make" did not complete successfully: exit code: 2',
                'exit code 2',
            ],
            'outdated bun lockfile' => [
                "error parsing lockfile: Outdated lockfile version\n"
                . 'failed to solve: process "/bin/sh -c bun install --frozen-lockfile" did not complete successfully: exit code: 1',
                'Bun lockfile',
            ],
            'frozen lockfile drift' => [
                "error: lockfile had changes, but lockfile is frozen\n"
                . 'failed to solve: process "/bin/sh -c bun install --frozen-lockfile" did not complete successfully: exit code: 1',
                'frozen install',
            ],
            'frozen bun from dockerfile snippet only' => [
                "WARNING: current commit information was not captured by the build\n"
                . "------\n"
                . " > [2/3] RUN bun install --frozen-lockfile:\n"
                . "------\n"
                . 'failed to solve: process "/bin/sh -c bun install --frozen-lockfile" did not complete successfully: exit code: 1',
                'frozen lockfile',
            ],

            // The Java triage. Every one of these is real output from an
            // app-support deploy, and in each the line the deploy summary used
            // to quote -- `mkdir: cannot create directory '/root'` from the
            // Maven entrypoint, or apt's `List directory ... Permission denied`
            // -- was on stderr ahead of the real cause and said nothing about
            // it.
            'java release newer than the JDK' => [
                '[ERROR] Failed to execute goal org.apache.maven.plugins:maven-compiler-plugin:3.11.0:compile'
                . " (default-compile) on project data: Fatal error compiling: error: release version 25 not supported\n"
                . '[ERROR] To see the full stack trace of the errors, re-run Maven with the -e switch.',
                'Java 25',
            ],
            'gradle toolchain the image does not carry' => [
                "Execution failed for task ':plugins:axelix-gradle-plugin:gradle810Test' (registered in build file "
                . "'plugins/axelix-gradle-plugin/build.gradle.kts').\n"
                . '> Cannot find a Java installation on your machine (Linux 7.0.0-43-generic amd64) matching: '
                . '{languageVersion=21, vendor=any vendor, implementation=vendor-specific, nativeImageCapable=false}. '
                . 'Toolchain download repositories have not been configured.',
                'Java 21 toolchain',
            ],
            'android application without the SDK' => [
                "Could not determine the dependencies of task ':androidApp:compileFossDebugJavaWithJavac'.\n"
                . '> SDK location not found. Define a valid SDK location with an ANDROID_HOME environment variable '
                . "or by setting the sdk.dir path in your project's local properties file at '/app/local.properties'.",
                'Android SDK',
            ],
            'maven frontend goal failed' => [
                '[ERROR] Failed to execute goal com.github.eirslett:frontend-maven-plugin:1.15.0:pnpm'
                . " (pnpm-build) on project keycloak-js-parent: Failed to run task: 'pnpm build' failed.",
                'frontend step',
            ],
            'maven missing child module' => [
                '[ERROR]   The project io.onedev:server:16.6.2 (/app/pom.xml) has 1 error'
                . "[ERROR]     Child module /app/server-ee/pom.xml of /app/pom.xml does not exist",
                'server-ee',
            ],
            'maven unresolvable parent pom' => [
                '[FATAL] Non-resolvable parent POM for org.xwiki.platform:xwiki-platform:18.8.0-SNAPSHOT:'
                . ' The following artifacts could not be resolved: org.xwiki.commons:xwiki-commons-pom:pom:18.8.0-SNAPSHOT (absent)',
                'could not assemble',
            ],
            'rust crate needs pkg-config' => [
                '  The pkg-config command could not be found',
                'development headers',
            ],
            'rust crate needs libclang' => [
                'Unable to find libclang: "couldn\'t find any valid shared libraries matching: [\'libclang.so\']"',
                '`libclang` (for bindgen)',
            ],
            'rust crate needs protoc' => [
                "error: failed to run custom build command for `chirpstack_api v4.20.0-test.2 (/app/api/rust)`\n"
                . 'Error: Custom { kind: NotFound, error: "Could not find `protoc`. If `protoc` is installed, try setting the `PROTOC` environment variable',
                '`protoc` (the Protocol Buffers compiler)',
            ],
            'rust crate needs cmake' => [
                "error: failed to run custom build command for `aws-lc-sys v0.41.0`\n"
                . "Missing dependency: cmake\n"
                . 'called `Result::unwrap()` on an `Err` value: "Required build dependency is missing. Halting build."',
                'needs `cmake`',
            ],
            'rust link step wants mold' => [
                "error: linking with `cc` failed: exit status: 1\n"
                . '  = note: LC_ALL="C" PATH="/usr/local/cargo/bin" "cc" "-m64" "-fuse-ld=mold" "-nodefaultlibs"' . "\n"
                . "  = note: collect2: fatal error: cannot find 'ld'\n"
                . "error: could not compile `quote` (build script) due to 1 previous error",
                'the `mold` linker, which the project selects with `-fuse-ld=mold`',
            ],
            'rust crate names itself' => [
                'error: failed to run custom build command for `openssl-sys v0.9.117`',
                'openssl-sys',
            ],
            'rust source does not compile' => [
                'error: could not compile `portable-atomic` (build script) due to 1 previous error',
                'portable-atomic',
            ],
        ];
    }

    /**
     * The `maven:` image's entrypoint runs as the account, and its `mkdir -p /root/.m2/repository` fails on stderr before
     * Maven runs; the real cause is the Maven goal further down.
     */
    public function test_a_maven_entrypoint_denial_does_not_mask_the_real_cause(): void
    {
        $output = <<<'OUT'
        mkdir: cannot create directory '/root': Permission denied
        [INFO] Scanning for projects...
        [ERROR] Failed to execute goal com.github.eirslett:frontend-maven-plugin:1.15.0:pnpm (pnpm-build) on project keycloak-js-parent: Failed to run task: 'pnpm build' failed.
        OUT;

        $this->assertStringContainsString(
            'frontend step',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /**
     * npm prints its own error object on any failed script, with a `killed` field and `signal: null`; `false` there is not
     * a kill. espocrm's real output: the build died in `phantomjs-prebuilt`'s `node install.js`.
     */
    public function test_npms_own_error_object_is_not_a_kill(): void
    {
        $output = <<<'OUT'
        npm error npm error   code: 2,
        npm error npm error   killed: false,
        npm error npm error   signal: null,
        npm error npm error   cmd: 'tar jxf /tmp/phantomjs-prebuilt'
        OUT;

        $this->assertNotSame('out-of-memory', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * ...while every form a real kill actually takes still matches: the
     * kernel's, npm's, Docker's and BuildKit's.
     */
    public function test_a_genuine_kill_is_still_out_of_memory(): void
    {
        foreach ([
            'runc: process exited: signal: killed',
            'Memory cgroup out of memory: Killed process 4242 (webpack)',
            'Out of memory: Killed process 1234 (node)',
            'State: OOMKilled',
            'did not complete successfully: exit code: 137',
        ] as $output) {
            $this->assertSame('out-of-memory', DeployFailureExplainer::match($output)['rule'] ?? null, $output);
        }
    }

    /**
     * Graylog on a 2500 MB plan: `yarn tsgo` was killed at the 5202 MB host
     * build cap, which the plan does not set. Telling the customer to buy a
     * bigger plan sent them after the wrong limit.
     */
    public function test_a_host_build_kill_does_not_blame_the_plan(): void
    {
        foreach ([
            "[INFO] \$ /app/graylog2-web-interface/node_modules/.bin/tsgo\nKilled\n",
            "[INFO] \$ /app/graylog2-web-interface/node_modules/.bin/tsgo\n[ERROR] Killed\n"
                . "[ERROR] error Command failed with exit code 137.\n",
        ] as $output) {
            $match = DeployFailureExplainer::match($output);

            $this->assertSame('out-of-memory', $match['rule'] ?? null, $output);
            $this->assertStringContainsString('DEPLOY_BUILD_MEMORY', $match['message']);
            $this->assertStringNotContainsString('than the plan allows', $match['message']);
        }
    }

    /**
     * A host build killed while its container was below its own limit was the server running
     * out (memory.events `oom_kill 1`, `oom 0`), and the kernel picks the build first. Neither of the limits the
     * out-of-memory message names would have helped, so it gets its own rule and says so.
     */
    public function test_a_host_build_killed_by_the_server_running_out_names_the_server(): void
    {
        foreach ([
            "▲ Next.js 16.4.2 (Turbopack)\nCreating an optimized production build ...\nKilled\n".DindHostBuilder::SERVER_OOM_REPORT."\n",
            "Gradle build daemon disappeared unexpectedly (it may have been killed or may have crashed)\n"
                .DindHostBuilder::SERVER_OOM_REPORT,
        ] as $output) {
            $match = DeployFailureExplainer::match($output);

            $this->assertSame('server-out-of-memory', $match['rule'] ?? null, $output);
            $this->assertStringContainsString('The server ran out of memory', $match['message']);
            $this->assertStringContainsString('does not help', $match['message']);
            $this->assertStringNotContainsString('Turbopack', $match['message']);
        }
    }

    /** The report of a kill at the build container's own limit is not the server's. */
    public function test_a_host_build_killed_at_its_own_limit_stays_out_of_memory(): void
    {
        $match = DeployFailureExplainer::match("npm run build\nKilled\n".DindHostBuilder::OOM_REPORT."\n");

        $this->assertSame('out-of-memory', $match['rule'] ?? null);
        $this->assertStringNotContainsString('The server ran out of memory', $match['message']);
    }

    /** A build in the account is held to the lower of the project's limit and the server's build memory. */
    public function test_a_kill_inside_the_account_names_both_limits(): void
    {
        $match = DeployFailureExplainer::match('#12 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 137');

        $this->assertSame('out-of-memory', $match['rule'] ?? null);
        $this->assertStringContainsString('the project\'s memory limit', $match['message']);
        $this->assertStringContainsString('DEPLOY_BUILD_MEMORY', $match['message']);
        $this->assertStringNotContainsString('does not change it', $match['message']);
    }

    /**
     * Fuobe and dify (Next.js 16): Turbopack's compiler was killed at the 8 GB host build cap
     * before any page worker started. Its memory sits outside the V8 heap and ignores the CPU count, so the message
     * names the server's build memory and says the heap does not bound it.
     */
    public function test_a_host_build_killed_while_turbopack_compiles_names_turbopack(): void
    {
        foreach ([
            "> node scripts/build-worker.mjs && next build\n▲ Next.js 16.4.2 (Turbopack)\n- Environments: .env\n"
                ."Creating an optimized production build ...\n ELIFECYCLE  Command failed with exit code 137.\nKilled\n"
                .DindHostBuilder::OOM_REPORT."\n",
            "Done in 14.3s using pnpm v12.21.0\n▲ Next.js 16.4.6 (Turbopack)\n"
                ."⚠ No build cache found.\nCreating an optimized production build ...\nKilled\n".DindHostBuilder::OOM_REPORT."\n",
        ] as $output) {
            $match = DeployFailureExplainer::match($output);

            $this->assertSame('out-of-memory', $match['rule'] ?? null, $output);
            $this->assertStringContainsString('Turbopack compiled the app', $match['message']);
            $this->assertStringContainsString('outside Node\'s heap', $match['message']);
            $this->assertStringContainsString('DEPLOY_BUILD_MEMORY', $match['message']);
            $this->assertStringContainsString('does not change it', $match['message']);
        }
    }

    /** The same kill inside the account's image build still names both limits. */
    public function test_an_account_build_killed_while_turbopack_compiles_names_both_limits(): void
    {
        $match = DeployFailureExplainer::match(
            "#14 3.1 ▲ Next.js 16.4.6 (Turbopack)\n#14 3.2 Creating an optimized production build ...\n"
                .'#14 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 137'
        );

        $this->assertSame('out-of-memory', $match['rule'] ?? null);
        $this->assertStringContainsString('Turbopack compiled the app', $match['message']);
        $this->assertStringContainsString('the project\'s memory limit', $match['message']);
        $this->assertStringNotContainsString('does not change it', $match['message']);
    }

    /**
     * Past the compile step (kubespec.dev, killed with 11 static generation workers), under webpack, or with no
     * banner, the kill is not Turbopack's and keeps the general host build message.
     */
    public function test_a_kill_outside_turbopack_compilation_keeps_the_general_message(): void
    {
        foreach ([
            "▲ Next.js 16.4.6 (Turbopack)\nCreating an optimized production build ...\n✓ Compiled successfully in 80s\n"
                ."Generating static pages using 11 workers (0/510) ...\nKilled\n".DindHostBuilder::OOM_REPORT,
            "▲ Next.js 16.4.2 (webpack)\nCreating an optimized production build ...\nKilled\n".DindHostBuilder::OOM_REPORT,
            "Creating an optimized production build ...\nKilled\n".DindHostBuilder::OOM_REPORT,
        ] as $output) {
            $match = DeployFailureExplainer::match($output);

            $this->assertSame('out-of-memory', $match['rule'] ?? null, $output);
            $this->assertStringNotContainsString('Turbopack', $match['message'], $output);
            $this->assertStringContainsString('DEPLOY_BUILD_MEMORY', $match['message']);
        }
    }

    /**
     * audioserve: rustc linking two LTO binaries ran the build out of memory.
     * The failing region ends at BuildKit's step line, before the
     * `ResourceExhausted` summary, and read as Rust code that does not compile.
     */
    public function test_a_step_that_could_not_allocate_memory_is_out_of_memory(): void
    {
        $output = <<<'OUT'
        #12 790.0 error: could not compile `audioserve` (test "test_binary")
        #12 790.0   process didn't exit successfully: `rustc --crate-name test_binary -C opt-level=3 -C lto -C codegen-units=1`
        #12 790.0 error: could not compile `audioserve` (bin "audioserve")
        #12 ERROR: process "/bin/sh -c cargo build --release && cargo test --release" did not complete successfully: cannot allocate memory
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('out-of-memory', $match['rule'] ?? null);
        $this->assertStringContainsString('ran out of memory', $match['message']);
    }

    /**
     * ...and the same for Rust, where the decoy is apt's permission error from
     * a `systemPackages()` best effort that runs as the account.
     */
    public function test_an_apt_denial_does_not_mask_a_rust_crate_failure(): void
    {
        $output = <<<'OUT'
        E: List directory /var/lib/apt/lists/partial is missing. - Acquire (13: Permission denied)
        error: failed to run custom build command for `rust-librocksdb-sys v0.39.0+10.5.1`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/rust-librocksdb-sys/build-script-build`
        OUT;

        $this->assertStringContainsString(
            'rust-librocksdb-sys',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /**
     * rauthy: the project's own crate's build script panics on a missing
     * data file, and the panic says what to run; it is not a dependency that
     * "compiles or links a C library".
     */
    public function test_a_panicking_build_script_is_quoted_and_the_project_crate_named(): void
    {
        $output = <<<'OUT'
        #14 118.2 error: failed to run custom build command for `rauthy-data v0.37.0-20260917 (/app/src/data)`
        #14 118.2
        #14 118.2 Caused by:
        #14 118.2   process didn't exit successfully: `/app/target/release/build/rauthy-data-1f/build-script-build` (exit status: 101)
        #14 118.2   --- stderr
        #14 118.2
        #14 118.2   thread 'main' (19722) panicked at src/data/build.rs:48:5:
        #14 118.2   assets/fido_mds/dataset.bin is missing and this is a release build. Run `just fido-mds-prep` to fetch it, then build again.
        #14 118.2   note: run with `RUST_BACKTRACE=1` environment variable to display a backtrace
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-failed', $match['rule'] ?? null);
        $this->assertStringContainsString("The project's Rust crate `rauthy-data", $match['message']);
        $this->assertStringContainsString('Run `just fido-mds-prep` to fetch it', $match['message']);
        $this->assertStringNotContainsString('C library', $match['message']);
    }

    /**
     * oxdraw: the build script reads `frontend/out/index.html`, which only the project's own
     * `npm run build` writes. The quoted panic was the whole answer before, and it names a step this
     * deploy has no way to run.
     */
    public function test_a_build_script_that_expects_a_frontend_build_names_that_step(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `oxdraw v0.2.1 (/app)`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/oxdraw-1/build-script-build` (exit status: 101)
        --- stdout
        cargo:rerun-if-changed=frontend/out
        --- stderr
        thread 'main' (2273) panicked at build.rs:13:13:
        Missing frontend/out/index.html. Run `npm install` and `npm run build` inside frontend/ before building oxdraw.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-frontend-not-built', $match['rule'] ?? null);
        $this->assertStringContainsString('Dockerfile that installs the frontend dependencies', $match['message']);
    }

    /**
     * gitjobs: its own `build.rs` needs the Tailwind CSS CLI (`which("tailwindcss")`) and bails with a plain
     * `Error:` line, no panic, so the generic rule left the cause out of the message.
     */
    public function test_a_build_script_that_needs_a_tool_outside_the_image_names_it(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `gitjobs-server v0.0.1 (/app/gitjobs-server)`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/gitjobs-server/893fa2baa23821c3/out/build_script_build` (exit status: 1)
        --- stdout
        cargo:rerun-if-changed=static
        cargo:rerun-if-changed=templates
        --- stderr
        Error: tailwindcss not found in PATH (required)
        warning: build failed, waiting for other jobs to finish...
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-tool-not-found', $match['rule'] ?? null);
        $this->assertStringContainsString("The project's Rust crate `gitjobs-server v0.0.1 (/app/gitjobs-server)`", $match['message']);
        $this->assertStringContainsString('runs `tailwindcss` in its build script', $match['message']);
        $this->assertStringContainsString('Dockerfile that installs `tailwindcss`', $match['message']);
    }

    /** opanel's pumpkin assets, which panic on a frontend dependency before Cargo runs. */
    public function test_a_missing_frontend_dependency_points_at_the_frontend_build(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `opanel-pumpkin-assets v2.3.0-pre1 (/app/pumpkin/assets)`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/opanel-pumpkin-assets-1/build-script-build` (exit status: 101)
        --- stderr
        thread 'main' (6771) panicked at pumpkin/assets/build.rs:48:13:
        frontend dependency vinext is missing; run `npm --prefix frontend ci` before invoking Cargo
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-frontend-not-built', $match['rule'] ?? null);
        $this->assertStringContainsString('runs cargo only', $match['message']);
    }

    /**
     * ds-free-api: `rust_embed` embeds `web/dist`, and the build script panics when `index.html` is not
     * there, naming `bun run build`. It says neither "Missing" nor "frontend", and in Chinese.
     */
    public function test_a_build_script_that_wants_a_built_dist_names_the_frontend_build(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `ds-free-api v0.5.1 (/app)`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/ds-free-api-1/build-script-build` (exit status: 101)
        --- stdout
        cargo:rerun-if-changed=web/dist
        cargo:rerun-if-changed=web/dist/index.html
        --- stderr
        thread 'main' (9187) panicked at build.rs:32:9:
        web/dist/index.html 缺失：rust_embed 会静默嵌入空资源，编译产物将不含管理面板。请先执行 `cd web && bun run build`（或 `just serve`，它会先构建前端）。
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-frontend-not-built', $match['rule'] ?? null);
        $this->assertStringContainsString('runs cargo only', $match['message']);
    }

    /**
     * mind-expander runs npm itself; when the build then still has no `dist/index.html` the npm output is the
     * cause, not a frontend step that never ran.
     */
    public function test_a_build_script_whose_own_npm_build_left_no_dist_keeps_the_quoted_panic(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `mind-expander v0.1.8 (/app)`
        --- stderr
        mind-expander: building viewer (npm run build)...
        thread 'main' (812) panicked at build.rs:75:9:
        viewer build finished but /app/viewer/dist/index.html is missing — check the npm output above
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-failed', $match['rule'] ?? null);
        $this->assertStringContainsString('check the npm output above', $match['message']);
    }

    /** The pre-1.73 panic form, from a registry dependency. */
    public function test_an_old_style_build_script_panic_is_quoted(): void
    {
        $output = "error: failed to run custom build command for `ring v0.16.20`\n"
            . "--- stderr\n"
            . "thread 'main' panicked at 'failed to execute command: No such file or directory', build.rs:12:5\n";

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('The Rust dependency `ring v0.16.20`', $message);
        $this->assertStringContainsString('It said: failed to execute command: No such file or directory.', $message);
    }

    /**
     * estrella: `libheif-sys`'s build script probes pkg-config for `libheif >= 1.23` and, with no
     * `.pc` file, fails without panicking. The generic sentence sent the user to read the log; the probe names both the
     * library and the floor it wants, so the message has to.
     */
    public function test_a_build_script_probing_pkg_config_names_the_library_and_its_floor(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `libheif-sys v5.3.1+1.23.1`
        Caused by:
          process didn't exit successfully: `/app/target/release/build/libheif-sys/1a56994613a0610c/out/build_script_build` (exit status: 1)
          --- stdout
          cargo:rerun-if-changed=build.rs
          cargo:error=
          pkg-config exited with status code 1
          > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags libheif 'libheif >= 1.23'

          The system library `libheif` required by crate `libheif-sys` was not found.
          The file `libheif.pc` needs to be installed and the PKG_CONFIG_PATH environment variable must contain its parent directory.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `libheif-sys` needs', $match['message']);
        $this->assertStringContainsString('the system library `libheif` 1.23 or newer', $match['message']);
        $this->assertStringContainsString('Dockerfile', $match['message']);
        $this->assertStringNotContainsString('its build script failed', $match['message']);
    }

    /**
     * qobine: `glib-sys` 0.22 probes `glib-2.0 >= 2.88` and the image has 2.74.6. pkgconf refuses the version, then
     * pkg-config-rs still says "was not found", so "the image does not carry it" sent the user to install what is there.
     */
    public function test_a_pkg_config_probe_refusing_an_older_library_names_the_version_the_image_carries(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `glib-sys v0.22.9`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/glib-sys/6d442d071b9a0e2f/out/build_script_build` (exit status: 1)
        --- stdout
        cargo:warning=
        pkg-config exited with status code 1
        > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags glib-2.0 'glib-2.0 >= 2.88'
        pkg-config output:
        Package dependency requirement 'glib-2.0 >= 2.88' could not be satisfied.
        Package 'glib-2.0' has version '2.74.6', required version is '>= 2.88'
        The system library `glib-2.0` required by crate `glib-sys` was not found.
        The file `glib-2.0.pc` needs to be installed and the PKG_CONFIG_PATH environment variable must contain its parent directory.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `glib-sys` needs the system library `glib-2.0` 2.88 or newer', $match['message']);
        $this->assertStringContainsString('the Rust build image carries glib-2.0 2.74.6', $match['message']);
        $this->assertStringContainsString('cannot upgrade it', $match['message']);
        $this->assertStringNotContainsString('does not carry it', $match['message']);
    }

    /** freedesktop pkg-config words the same refusal `Requested '<lib> >= <floor>' but version of <Name> is <version>`. */
    public function test_the_freedesktop_pkg_config_wording_of_a_too_old_library_is_read_too(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `glib-sys v0.22.9`
          --- stderr
          pkg-config exited with status code 1
          > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags glib-2.0 'glib-2.0 >= 2.88'
          Requested 'glib-2.0 >= 2.88' but version of GLib is 2.74.6
          The system library `glib-2.0` required by crate `glib-sys` was not found.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('the Rust build image carries glib-2.0 2.74.6', $match['message']);
    }

    /** The older pkg-config-rs wording, and a probe that names no floor. */
    public function test_a_pkg_config_probe_without_a_floor_still_names_the_library(): void
    {
        $output = "error: failed to run custom build command for `alsa-sys v0.3.1`\n"
            . "could not find system library 'alsa' required by the 'alsa-sys' crate\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `alsa-sys` needs the system library `alsa`', $match['message']);
        $this->assertStringNotContainsString('or newer', $match['message']);
    }

    /**
     * pkg-config-rs prints pkg-config's own `Package augeas was not found in the pkg-config search path` above the line
     * that names the crate: the generic "needs development headers … see the log" must not take the failure first
     * (rudder).
     */
    public function test_a_pkg_config_probe_from_a_rust_build_script_is_not_left_to_the_generic_headers_rule(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `raugeas_sys v1.1.0`
          --- stderr
          pkg-config exited with status code 1
          > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags augeas 'augeas >= 1.13.0'
          Package augeas was not found in the pkg-config search path.
          The system library `augeas` required by crate `raugeas_sys` was not found.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `raugeas_sys` needs the system library `augeas` 1.13.0 or newer', $match['message']);
    }

    /**
     * The region a failure is explained from stops at pkg-config's output, before pkg-config-rs names the crate
     * (iroh-live): Cargo's line and the probe's echoed command say the same.
     */
    public function test_a_cut_off_pkg_config_probe_is_named_from_cargos_line_and_the_echoed_command(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `libspa-sys v0.10.1`
        Caused by:
          process didn't exit successfully: `/app/target/release/build/libspa-sys/e3f33a8add3176e7/out/build_script_build` (exit status: 101)
          --- stdout
          --- stderr
          thread 'main' (6082) panicked at libspa-sys-0.10.1/build.rs:10:10:
          Cannot find libraries: PkgConfig(
          pkg-config exited with status code 1
          > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags libpipewire-0.3 'libpipewire-0.3 >= 0.3'
          Package libpipewire-0.3 was not found in the pkg-config search path.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `libspa-sys` needs the system library `libpipewire-0.3`', $match['message']);
        $this->assertStringNotContainsString('v0.10.1', $match['message']);
    }

    /** `libudev-sys` unwraps the probe's error, so Rust prints it Debug-formatted: one line, its newlines as `\n`. */
    public function test_an_unwrapped_pkg_config_probe_is_named_from_its_escaped_command(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `libudev-sys v0.1.4`
          --- stderr
          thread 'main' (7279) panicked at libudev-sys-0.1.4/build.rs:38:41:
          called `Result::unwrap()` on an `Err` value: "\npkg-config exited with status code 1\n> PKG_CONFIG_ALLOW_SYSTEM_LIBS=1 PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags libudev\n\npkg-config output:\n  Package libudev was not found in the pkg-config search path.\n"
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `libudev-sys` needs the system library `libudev` with', $match['message']);
    }

    /**
     * A crate that links a system library the image lacks (`pcap` without libpcap-dev) fails at rustc's link step, and
     * cargo still ends with "could not compile": the sentence blamed the project's code. GNU ld and lld word it apart.
     */
    public function test_a_system_library_the_linker_cannot_find_is_not_reported_as_code_that_does_not_compile(): void
    {
        foreach ([
            '= note: /usr/bin/ld: cannot find -lpcap: No such file or directory',
            '= note: rust-lld: error: unable to find library -lpcap',
        ] as $linker) {
            $output = "#9 13.99 error: linking with `cc` failed: exit status: 1\n"
                ."#9 13.99   |\n"
                ."#9 13.99   = note: LC_ALL=\"C\" \"cc\" \"-m64\" \"-Wl,-Bdynamic\" \"-lpcap\" \"-lgcc_s\"\n"
                ."#9 13.99   {$linker}\n"
                ."#9 13.99           collect2: error: ld returned 1 exit status\n"
                ."#9 14.00 error: could not compile `h37rust` (bin \"h37rust\") due to 1 previous error\n";

            $match = DeployFailureExplainer::match($output);

            $this->assertSame('rust-link-system-library', $match['rule'] ?? null, $linker);
            $this->assertStringContainsString('cannot link the system library `pcap` (`-lpcap`)', $match['message']);
            $this->assertStringNotContainsString('does not compile', $match['message']);
        }
    }

    /** Bake's refusal of a build path outside the project named a CLI flag the user cannot pass. */
    public function test_a_compose_build_outside_the_project_is_named_in_the_users_terms(): void
    {
        $match = DeployFailureExplainer::match('additional privileges requested: pass "--allow=fs.read=.." to grant requested privileges');

        $this->assertSame('compose-build-outside-project', $match['rule'] ?? null);
        $this->assertStringContainsString('points at `..`', $match['message']);
        $this->assertStringNotContainsString('--allow', $match['message']);
    }

    /** A pkg-config failure outside a Rust build script keeps the generic headers sentence. */
    public function test_a_pkg_config_failure_outside_cargo_stays_with_the_headers_rule(): void
    {
        $output = "Package libffi was not found in the pkg-config search path.\n"
            . "error: command '/usr/bin/gcc' failed with exit code 1\n";

        $this->assertSame('native-library-headers-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * The real beszel failure: BuildKit echoes the failing RUN instruction,
     * which contains our own marker text. Matching that would report "no
     * runnable program" when the truth is that embedded assets are missing.
     */
    public function test_does_not_mistake_the_echoed_dockerfile_for_build_output(): void
    {
        $output = <<<'OUT'
#9 10.97 internal/site/embed.go:9:12: pattern all:dist: no matching files found
#9 ERROR: process "/bin/sh -c apk add --no-cache git && go build -o app ./internal/cmd/hub" did not complete successfully
------
 > [4/4] RUN apk add --no-cache git && go build -o app ./internal/cmd/hub && { [ -x app ] || { echo "PANELALPHA: no runnable Go program found"; exit 1; }; }:
10.97 internal/site/embed.go:9:12: pattern all:dist: no matching files found
------
panelalpha.Dockerfile:7
   7 | >>> RUN apk add --no-cache git && go build -o app ./internal/cmd/hub && { [ -x app ] || { echo "PANELALPHA: no runnable Go program found"; exit 1; }; }
failed to solve: process "/bin/sh -c apk add ..." did not complete successfully: exit code: 1
OUT;

        $explanation = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('embeds files', $explanation);
        $this->assertStringNotContainsString('No runnable program', $explanation);
    }

    public function test_reports_a_missing_entrypoint_from_real_build_output(): void
    {
        $output = "#9 0.412 PANELALPHA: no runnable Go program found\n"
            . 'failed to solve: process "/bin/sh -c go build" did not complete successfully: exit code: 1';

        $this->assertStringContainsString(
            'No runnable program was found',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    public function test_says_nothing_when_it_recognises_nothing(): void
    {
        $this->assertNull(DeployFailureExplainer::explain('something entirely unfamiliar happened'));
        $this->assertNull(DeployFailureExplainer::explain('   '));
    }

    public function test_it_explains_a_placeholder_setting_the_app_rejected(): void
    {
        $output = 'The Environment variables has failed the following validations: '
            . '{"isNotIn":"APP_SECRET should not be one of the following values: REPLACE_WITH_LONG_SECRET"}';

        $this->assertStringContainsString(
            'placeholder value',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    public function test_it_explains_a_database_password_left_over_from_an_earlier_deploy(): void
    {
        $output = 'PostgresError: password authentication failed for user "docmost"';

        $this->assertStringContainsString(
            'could not sign in to its database',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /**
     * The failure that made github.com/nextcloud/server report a Node version
     * nothing in it asks for. npm prints EBADENGINE as a *warning* and carries
     * on installing; the range in it belongs to a transitive dependency, not
     * to the project. The build failed for its own reasons and this rule put
     * an impossible sentence on it.
     */
    public function test_ignores_the_node_engine_range_in_an_npm_warning(): void
    {
        $output = <<<'OUT'
npm warn EBADENGINE Unsupported engine {
npm warn EBADENGINE   package: '@nextcloud/calendar-availability-vue@3.0.0',
npm warn EBADENGINE   required: { node: '^22.0.0', npm: '^10.5.0' },
npm warn EBADENGINE   current: { node: 'v24.20.0', npm: '11.19.0' }
npm warn EBADENGINE }
OUT;

        $this->assertNull(DeployFailureExplainer::explain($output));
    }

    /** engine-strict, where npm really does refuse, still gets named. */
    public function test_explains_a_node_engine_mismatch_npm_treated_as_an_error(): void
    {
        $output = <<<'OUT'
npm error code EBADENGINE
npm error engine Unsupported engine
npm error engine   required: { node: '^22.0.0' }
npm error engine   current: { node: 'v24.20.0' }
OUT;

        $this->assertSame(
            'This project needs Node ^22.0.0, which does not match the version used to build it.',
            DeployFailureExplainer::explain($output)
        );
    }

    /**
     * What npm 11 prints under engine-strict (Expensify/App): the ranges are JSON on `notsup` lines, with `bun`
     * first, not the `required: { node: ... }` form.
     */
    public function test_explains_npm_engine_strict_refusal_of_an_exact_pin(): void
    {
        $output = <<<'OUT'
#10 3.838 npm error code EBADENGINE
#10 3.838 npm error engine Unsupported engine
#10 3.839 npm error engine Not compatible with your version of node/npm: new.expensify@9.5.58-2
#10 3.840 npm error notsup Not compatible with your version of node/npm: new.expensify@9.5.58-2
#10 3.840 npm error notsup Required: {"bun":"1.4.4","node":"26.12.1","npm":"11.20.0"}
#10 3.840 npm error notsup Actual:   {"node":"v26.14.0","npm":"11.21.3"}
#10 3.841 npm error A complete log of this run can be found in: /root/.npm/_logs/2026-12-04T04_58_11_483Z-debug-0.log
#10 ERROR: process "/bin/sh -c HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund" did not complete successfully: exit code: 1
OUT;

        $this->assertSame([
            'rule' => 'node-engine-mismatch',
            'message' => 'new.expensify@9.5.58-2 requires Node 26.12.1 and npm 11.20.0 (package.json engines), but the build '
                .'ran Node 26.14.0 and npm 11.21.3, and the project\'s npm configuration (engine-strict, usually in .npmrc) '
                .'makes npm refuse any difference. The engine builds on the newest release of the Node major the project '
                .'asks for, so a pin to one exact version fails whenever a newer release ships. Allow a range in engines '
                .'(for example "^26.12.1"), or remove engine-strict=true from .npmrc.',
        ], DeployFailureExplainer::match($output));
    }

    /** npm 6's `npm ERR!` form, with a range rather than a pin. */
    public function test_explains_npm_engine_strict_refusal_of_a_range(): void
    {
        $output = <<<'OUT'
npm ERR! code ENOTSUP
npm ERR! notsup Unsupported engine for some-app@1.0.0: wanted: {"node":">=28"} (current: {"node":"26.14.0","npm":"11.21.3"})
npm ERR! notsup Not compatible with your version of node/npm: some-app@1.0.0
npm ERR! notsup Required: {"node":">=28"}
npm ERR! notsup Actual:   {"npm":"11.21.3","node":"v26.14.0"}
OUT;

        $this->assertSame(
            'some-app@1.0.0 requires Node >=28 (package.json engines), but the build ran Node 26.14.0, and the project\'s '
                .'npm configuration (engine-strict, usually in .npmrc) makes npm refuse any difference. Make engines allow '
                .'the Node version the project is built with, or remove engine-strict=true from .npmrc.',
            DeployFailureExplainer::explain($output)
        );
    }

    /**
     * CodeverDotDev/codever: the committed package-lock.json resolves its tarballs from a private
     * Azure Artifacts feed, so the anonymous `npm ci` gets E401, which npm words as an invalid token.
     */
    public function test_explains_an_npm_install_refused_by_a_private_registry(): void
    {
        $output = <<<'OUT'
#10 1.893 npm error code E401
#10 1.893 npm error Unable to authenticate, your authentication token seems to be invalid.
#10 1.894 npm error To correct this please try logging in again with:
#10 1.894 npm error   npm login
#10 1.895 npm error A complete log of this run can be found in: /root/.npm/_logs/2026-12-04T05_55_17_228Z-debug-0.log
#10 ERROR: process "/bin/sh -c HUSKY=0 LEFTHOOK=0 CI=1 npm ci --no-audit --no-fund" did not complete successfully: exit code: 1
OUT;

        $this->assertSame([
            'rule' => 'package-registry-auth-required',
            'message' => 'A package registry the install reads from refused to serve the project\'s dependencies without a '
                .'login (E401). That is the project\'s own setup: its lockfile\'s resolved URLs or its .npmrc point the '
                .'install at a private registry or send it a token, and a deploy has no registry credentials. Point the project at a public registry — delete the lockfile, run the install against '
                .'registry.npmjs.org and commit the result — and remove the private registry or _authToken line from .npmrc.',
        ], DeployFailureExplainer::match($output));
    }

    public function test_names_the_registry_host_when_the_refusal_quotes_a_url(): void
    {
        $output = "gyp http GET https://nodejs.org/download/release/v22.23.2/node-v22.23.2-headers.tar.gz\n"
            ."npm error code E401\n"
            ."npm error 401 Unauthorized - GET https://npm.pkg.github.com/@acme%2fwidgets - authentication token not provided\n";

        $this->assertStringStartsWith(
            'The package registry npm.pkg.github.com refused to serve the project\'s dependencies without a login (E401).',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /** pnpm 10 and pnpm 12 word the same refusal differently; both name the URL. */
    public function test_explains_a_pnpm_install_refused_by_a_private_registry(): void
    {
        $pnpm10 = " ERR_PNPM_FETCH_401  GET https://pkgs.dev.azure.com/acme/web/_packaging/npm/npm/registry/@acme%2Fui: Unauthorized - 401\n"
            ."\nNo authorization header was set for the request.\n";
        $pnpm12 = "Error: ERR_PNPM_PACKAGE_MANAGER_ADD_RESOLVE_LATEST\n\n  × adding a new package\n"
            ."  ╰─▶ Failed to resolve the latest version of @acme/ui: Failed to fetch metadata from "
            ."https://pkgs.dev.azure.com/acme/web/_packaging/npm/npm/registry/@acme%2Fui: HTTP status client error (401 Unauthorized)\n";

        $this->assertSame('package-registry-auth-required', DeployFailureExplainer::match($pnpm10)['rule'] ?? null);
        $this->assertStringStartsWith(
            'The package registry pkgs.dev.azure.com refused to serve the project\'s dependencies without a login (ERR_PNPM_FETCH_401).',
            (string) DeployFailureExplainer::explain($pnpm10)
        );
        $this->assertStringStartsWith(
            'The package registry pkgs.dev.azure.com refused to serve the project\'s dependencies without a login (HTTP 401).',
            (string) DeployFailureExplainer::explain($pnpm12)
        );
    }

    /**
     * A real npm error earlier in the log must not reach forward and borrow
     * the range out of an unrelated warning further down.
     */
    public function test_does_not_borrow_a_range_from_a_later_warning(): void
    {
        $output = <<<'OUT'
npm error engine Unsupported engine for some-package
npm warn EBADENGINE Unsupported engine {
npm warn EBADENGINE   required: { node: '^20.0.0' },
npm warn EBADENGINE }
OUT;

        $this->assertNull(DeployFailureExplainer::explain($output));
    }

    /**
     * github.com/23blocks-OS/ai-maestro: its Containerfile builds on node:20.19.2 while package.json asks for ">=22", and
     * yarn 1 refuses before installing anything. The fix is the repository's own FROM line.
     */
    public function test_explains_a_yarn_node_engine_refusal_in_a_repository_containerfile(): void
    {
        $output = <<<'OUT'
#9 [4/7] RUN yarn install --frozen-lockfile && yarn cache clean
#9 0.412 yarn install v1.22.22
#9 0.498 [1/5] Validating package.json...
#9 0.503 error ai-maestro@0.106.261: The engine "node" is incompatible with this module. Expected version ">=22". Got "20.19.2"
#9 0.511 error Found incompatible module.
#9 0.512 info Visit https://yarnpkg.com/en/docs/cli/install for documentation about this command.
#9 ERROR: process "/bin/sh -c yarn install --frozen-lockfile && yarn cache clean" did not complete successfully: exit code: 1
------
Containerfile:20
--------------------
  18 |
  19 |     # Install dependencies as root (native modules need build tools)
  20 | >>> RUN yarn install --frozen-lockfile && yarn cache clean
OUT;

        $this->assertSame(
            ['rule' => 'node-engine-mismatch', 'message' => 'This project needs Node >=22, but the build ran Node 20.19.2. '
                ."The Node version comes from the base image in the repository's Containerfile: change its FROM line "
                .'to a Node image that satisfies >=22, then deploy again.'],
            DeployFailureExplainer::match($output)
        );
    }

    /**
     * A repository Dockerfile `FROM node:20-bookworm-slim` for `engines.node >=22`: the failure
     * region is step #8's own lines and stops above BuildKit's `Dockerfile:4`, so the sentence lost its FROM-line advice. The
     * full output it was selected from carries the file.
     */
    public function test_a_yarn_node_engine_refusal_finds_the_dockerfile_outside_the_failure_region(): void
    {
        $output = <<<'OUT'
#4 [1/4] FROM docker.io/library/node:20-bookworm-slim
#4 DONE 10.1s
#6 [2/4] WORKDIR /app
#6 DONE 0.1s
#7 [3/4] COPY package.json ./
#7 DONE 0.1s
#8 [4/4] RUN yarn install && yarn cache clean
#8 1.396 yarn install v1.22.22
#8 1.419 info No lockfile found.
#8 1.426 [1/5] Validating package.json...
#8 1.431 error fxt-yarn@1.0.0: The engine "node" is incompatible with this module. Expected version ">=22". Got "20.20.2"
#8 1.442 error Found incompatible module.
#8 1.442 info Visit https://yarnpkg.com/en/docs/cli/install for documentation about this command.
#8 ERROR: process "/bin/sh -c yarn install && yarn cache clean" did not complete successfully: exit code: 1
------
 > [4/4] RUN yarn install && yarn cache clean:
1.396 yarn install v1.22.22
1.419 info No lockfile found.
1.426 [1/5] Validating package.json...
1.431 error fxt-yarn@1.0.0: The engine "node" is incompatible with this module. Expected version ">=22". Got "20.20.2"
1.442 error Found incompatible module.
1.442 info Visit https://yarnpkg.com/en/docs/cli/install for documentation about this command.
------
Dockerfile:4
--------------------
   2 |     WORKDIR /app
   3 |     COPY package.json ./
   4 | >>> RUN yarn install && yarn cache clean
   5 |     CMD ["node","index.js"]
   6 |
--------------------
failed to solve: process "/bin/sh -c yarn install && yarn cache clean" did not complete successfully: exit code: 1
OUT;
        $region = FailureOutput::select($output);
        $this->assertStringNotContainsString('Dockerfile:4', $region);

        $this->assertSame(
            'This project needs Node >=22, but the build ran Node 20.20.2.',
            DeployFailureExplainer::explain($region)
        );
        $this->assertSame(
            ['rule' => 'node-engine-mismatch', 'message' => 'This project needs Node >=22, but the build ran Node 20.20.2. '
                ."The Node version comes from the base image in the repository's Dockerfile: change its FROM line "
                .'to a Node image that satisfies >=22, then deploy again.'],
            DeployFailureExplainer::match($region, $output)
        );
    }

    /** The engine's own generated Dockerfile: it chose the Node image, so there is no repository FROM line to change. */
    public function test_a_yarn_node_engine_refusal_in_the_engines_generated_dockerfile_names_no_from_line(): void
    {
        $output = <<<'OUT'
#9 0.503 error my-app@1.0.0: The engine "node" is incompatible with this module. Expected version ">=24". Got "22.21.1"
#9 0.511 error Found incompatible module.
#9 ERROR: process "/bin/sh -c yarn install" did not complete successfully: exit code: 1
------
panelalpha.Dockerfile:7
OUT;

        $this->assertSame(
            'This project needs Node >=24, but the build ran Node 22.21.1.',
            DeployFailureExplainer::explain($output)
        );
        $this->assertSame(
            'This project needs Node >=24, but the build ran Node 22.21.1.',
            DeployFailureExplainer::explain(FailureOutput::select($output), $output)
        );
    }

    /** Outside a repository Dockerfile the engine chose the Node, so there is no FROM line to point at. */
    public function test_explains_a_yarn_node_engine_refusal_in_a_host_build(): void
    {
        $output = <<<'OUT'
yarn install v1.22.22
[1/5] Validating package.json...
error my-app@1.0.0: The engine "node" is incompatible with this module. Expected version "^24.0.0". Got "22.21.1"
error Found incompatible module.
OUT;

        $this->assertSame(
            'This project needs Node ^24.0.0, but the build ran Node 22.21.1.',
            DeployFailureExplainer::explain($output)
        );
    }

    /** Yarn only reports an optional dependency's engine range; the install goes on, so that line names nothing. */
    public function test_ignores_a_yarn_node_engine_notice_for_an_optional_dependency(): void
    {
        $output = <<<'OUT'
info fsevents@2.3.3: The engine "node" is incompatible with this module. Expected version ">=24". Got "22.21.1"
warning some-tool@1.0.0: The engine "node" is incompatible with this module. Expected version ">=24". Got "22.21.1"
OUT;

        $this->assertNull(DeployFailureExplainer::explain($output));
    }

    /**
     * github.com/letterpad/letterpad (compose, Engine 2.3.x): its Dockerfile installs with yarn 1 while package.json
     * asks for `eslint-config-custom` as `workspace:*`, a protocol only Bun, pnpm and Yarn Berry read. The deploy
     * ended as "A build step failed (exit code 1)", which does not say the repository's own install line is the cause.
     */
    public function test_a_yarn_1_install_of_a_workspace_protocol_range_is_explained(): void
    {
        $output = <<<'OUT'
#11 [builder  5/14] RUN yarn install --ignore-engines
#11 0.819 yarn install v1.22.19
#11 0.841 info No lockfile found.
#11 0.867 [1/4] Resolving packages...
#11 2.500 error Couldn't find any versions for "eslint-config-custom" that matches "workspace:*"
#11 2.600 info Visit https://yarnpkg.com/en/docs/cli/install for documentation about this command.
#11 ERROR: process "/bin/sh -c yarn install --ignore-engines" did not complete successfully: exit code: 1
------
Dockerfile:8
--------------------
   7 |     ENV CYPRESS_INSTALL_BINARY 0
   8 | >>> RUN yarn install --ignore-engines
OUT;

        $this->assertSame(
            ['rule' => 'yarn-1-workspace-protocol', 'message' => 'A build step installs with Yarn 1, which treats '
                .'`workspace:` as a version to fetch from the npm registry, so `eslint-config-custom` cannot be resolved '
                .'— that range is the protocol Bun, pnpm and Yarn Berry use to link a package from the same repository. '
                .'Install with the package manager the project pins (its `packageManager` field and lockfile, e.g. '
                .'`bun install` with its bun.lockb), or with the Dockerfile the repository ships for that.'],
            DeployFailureExplainer::match($output)
        );
    }

    /** Yarn 1 reporting an ordinary version that is not published is not the workspace protocol. */
    public function test_a_yarn_1_install_of_a_plain_missing_version_is_not_the_workspace_protocol(): void
    {
        $output = "yarn install v1.22.19\nerror Couldn't find any versions for \"left-pad\" that matches \"^99.0.0\"\n";

        $this->assertNotSame('yarn-1-workspace-protocol', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * Pelican Panel's compose builds `FROM localhost:5000/base-php`, a registry that exists only inside its own CI; Huginn
     * asks for `ruby:3.4.0-slim-bookworm`, a patch tag Docker Hub has pruned. Neither says "manifest unknown", and neither
     * is `app_did_not_start`: the container was never built.
     */
    public function test_an_unreachable_registry_is_a_base_image_problem(): void
    {
        $output = 'failed to solve: localhost:5000/base-php:amd64: failed to do request: '
            . 'Head "https://localhost:5000/v2/base-php/manifests/amd64": '
            . 'dial tcp [::1]:5000: connect: connection refused';

        $this->assertSame('base-image-unavailable', DeployFailureExplainer::match($output)['rule']);
    }

    public function test_a_pruned_tag_is_a_base_image_problem(): void
    {
        $output = 'failed to solve: failed to resolve source metadata for '
            . 'docker.io/library/ruby:3.4.0-slim-bookworm: not found';

        $this->assertSame('base-image-not-found', DeployFailureExplainer::match($output)['rule']);
    }

    /**
     * `FROM ghcr.io/alphagov/govuk-ruby-base:4.0` is published for linux/arm64 only; BuildKit's
     * `no match for platform in manifest: not found` is an architecture mismatch, not a missing tag.
     */
    public function test_an_image_published_for_another_architecture_is_not_a_missing_one(): void
    {
        $output = "#4 [worker internal] load metadata for ghcr.io/alphagov/govuk-ruby-base:4.0\n"
            ."#4 ERROR: no match for platform in manifest: not found\n"
            ."target worker: failed to solve: ghcr.io/alphagov/govuk-ruby-base:4.0: failed to resolve source "
            ."metadata for ghcr.io/alphagov/govuk-ruby-base:4.0: no match for platform in manifest: not found";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'The base image ghcr.io/alphagov/govuk-ruby-base:4.0 could not be downloaded: its registry publishes it only for another CPU architecture',
            (string) $match['message']
        );
        $this->assertStringNotContainsString('does not exist', (string) $match['message']);
    }

    /** containerd's wording, which reaches the rule through a reference error rather than a source-metadata one. */
    public function test_the_reference_wording_of_a_platform_mismatch_is_recognised_too(): void
    {
        $output = 'Error response from daemon: failed to resolve reference "docker.io/acme/app:1": '
            .'docker.io/acme/app:1: does not match the specified platform: wanted linux/amd64, actual linux/arm64';

        $this->assertStringContainsString('another CPU architecture', (string) DeployFailureExplainer::explain($output));
    }

    /**
     * The registry rules are worded for BuildKit, not for the phrase alone --
     * an application failing to reach its own database says "Connection
     * refused" too, and must not be reported as a missing base image.
     */
    public function test_an_application_connection_error_is_not_a_registry_error(): void
    {
        $match = DeployFailureExplainer::match('SQLSTATE[HY000] [2002] Connection refused');

        $this->assertNotSame('base-image-unavailable', $match['rule'] ?? null);
    }

    /**
     * pictshare's compose names `HaschekSolutions/pictshare:3`. The
     * daemon takes the capitalised first component for a registry host and
     * fails on DNS, which read as "may not exist, may be private, or its
     * registry may be unreachable" -- none of which is what went wrong.
     */
    public function test_an_uppercase_image_name_is_named_as_invalid_not_as_unreachable(): void
    {
        $dns = TestNetwork::DOCKER_DNS;
        $output = <<<OUT
 Image HaschekSolutions/pictshare:3 Pulling
 Image HaschekSolutions/pictshare:3 Error failed to resolve reference "HaschekSolutions/pictshare:3": failed to do request: Head "https://HaschekSolutions/v2/pictshare/manifests/3": dial tcp: lookup HaschekSolutions on {$dns}:53: no such host
Error response from daemon: failed to resolve reference "HaschekSolutions/pictshare:3": failed to do request: Head "https://HaschekSolutions/v2/pictshare/manifests/3": dial tcp: lookup HaschekSolutions on {$dns}:53: no such host
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('image-reference-invalid', $match['rule'] ?? null);
        $this->assertStringContainsString('"HaschekSolutions/pictshare:3" is not valid', $match['message']);
        $this->assertStringContainsString('"hascheksolutions/pictshare:3"', $match['message']);
    }

    public function test_the_lowercase_form_keeps_the_tag_as_written(): void
    {
        $match = DeployFailureExplainer::match(
            'Error response from daemon: failed to resolve reference "Acme/app:RC1": failed to do request'
        );

        $this->assertStringContainsString('"acme/app:RC1"', $match['message'] ?? '');
    }

    public function test_a_real_registry_host_is_not_an_invalid_name(): void
    {
        foreach (['Registry.example.com/app:1', 'localhost:5000/app:1', 'ghcr.io/acme/app:1', 'acme/app:1'] as $ref) {
            $match = DeployFailureExplainer::match(
                "Error response from daemon: failed to resolve reference \"{$ref}\": not found"
            );

            $this->assertSame('base-image-not-found', $match['rule'] ?? null, $ref);
        }
    }

    public function test_compose_refusing_a_capitalised_single_name_is_invalid_too(): void
    {
        $match = DeployFailureExplainer::match(
            'invalid reference format: repository name (library/MyApp) must be lowercase'
        );

        $this->assertSame('image-reference-invalid', $match['rule'] ?? null);
    }

    /**
     * remix-project names `image: remixproject/remix-ide:$TAG` and ships no .env, so compose
     * interpolates an empty tag and the daemon answers for it -- on every install, with nothing a
     * reader can act on.
     */
    public function test_an_image_left_with_an_empty_tag_is_named(): void
    {
        $match = DeployFailureExplainer::match(
            "Starting application (docker compose up -d)\n"
            ."unable to get image 'remixproject/remix-ide:': Error response from daemon: invalid reference format"
        );

        $this->assertSame('compose-image-unusable', $match['rule'] ?? null);
        $this->assertStringContainsString('"remixproject/remix-ide:"', $match['message']);
        $this->assertStringContainsString('tag is empty', $match['message']);
        $this->assertStringContainsString("not set in the project's environment", $match['message']);
    }

    /** LanternOps/breeze: a placeholder from the repository's own .env.example where a digest belongs. */
    public function test_a_placeholder_where_a_digest_belongs_is_named_as_such(): void
    {
        $match = DeployFailureExplainer::match(
            "unable to get image 'ghcr.io/lanternops/breeze/api@sha256:replace-with-signed-release-digest': "
            .'Error response from daemon: invalid reference format'
        );

        $this->assertSame('compose-image-unusable', $match['rule'] ?? null);
        $this->assertStringContainsString('@sha256:replace-with-signed-release-digest', $match['message']);
        $this->assertStringContainsString('placeholder', $match['message']);
        $this->assertStringContainsString('.env.example', $match['message']);
    }

    /**
     * The preflight that names the service and the variable itself (ComposeImageRefs, in the
     * compose deploy code) says more than this rule can, so its message has to come through word
     * for word.
     */
    public function test_the_preflights_own_message_is_kept_word_for_word(): void
    {
        $message = "The compose file names an image Docker cannot use, so the app did not start:\n"
            .'- service "web": "nginx:$FXT_TAG" resolves to "nginx:"; its tag is empty because FXT_TAG is not '
            ."set in the project's environment.\n"
            .'Docker refuses such a reference as "invalid reference format". Set the value, or give the image a '
            .'complete name (a repository and a tag or a digest), and deploy again.';

        $match = DeployFailureExplainer::match('Failed to start app: '.$message);

        $this->assertSame('compose-image-unusable', $match['rule'] ?? null);
        $this->assertSame($message, $match['message']);
    }

    /** A reference docker can read, refused for another reason, is not this rule's failure. */
    public function test_a_pull_refused_for_another_reason_is_not_called_unusable(): void
    {
        $match = DeployFailureExplainer::match(
            "unable to get image 'nginx:1.27': Error response from daemon: pull access denied for nginx"
        );

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
    }

    /** Rate limiting is still its own answer, ranked above the general rule. */
    public function test_rate_limiting_still_wins(): void
    {
        $output = 'toomanyrequests: You have reached your pull rate limit';

        $this->assertSame('registry-rate-limited', DeployFailureExplainer::match($output)['rule']);
    }

    /** Foodsoft: the image exists, a layer came back corrupted from the mirror. */
    public function test_a_layer_digest_mismatch_is_not_a_missing_base_image(): void
    {
        $output = 'failed commit on ref "layer-sha256:5c1e0a5b4f2b": commit failed: unexpected commit digest '
            . 'sha256:e3b0c44298fc, expected sha256:5c1e0a5b4f2b: failed precondition';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('layer-digest-mismatch', $match['rule'] ?? null);
        $this->assertStringContainsString('corrupted', $match['message']);
        $this->assertStringContainsString('retrying', $match['message']);
    }

    /**
     * Leon's install fails on `better-sqlite3` and Supabase's on `node-pty`,
     * both with 4KB of gyp output; it is not app_did_not_start, since no
     * container was built.
     */
    public function test_a_missing_python_for_node_gyp_is_explained(): void
    {
        $output = "better-sqlite3 install\$ node-gyp rebuild\n"
            . "gyp ERR! find Python checking if \"python3\" can be used\n"
            . "gyp ERR! stack Error: Could not find any Python installation to use\n"
            . '[ELIFECYCLE] Command failed with exit code 1.';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-toolchain-missing', $match['rule']);
        $this->assertStringContainsString('compiled during install', $match['message']);
    }

    /**
     * A compose project builds the repository's own Dockerfile, where neither the engine nor an
     * image a panelalpha.yaml names can add the toolchain -- so the sentence has to point at the
     * Dockerfile too, that being the only place the reader can fix it.
     */
    public function test_the_missing_toolchain_sentence_names_the_project_dockerfile(): void
    {
        $output = "#11 15.51 npm error path /app/node_modules/better-sqlite3\n"
            . "#11 15.51 npm error command sh -c node-gyp rebuild\n"
            . "#11 15.51 npm error gyp ERR! find Python\n"
            . "#11 15.51 npm error gyp ERR! stack Error: Could not find any Python installation to use\n"
            . '#11 ERROR: process "/bin/sh -c npm ci" did not complete successfully: exit code: 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-toolchain-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('Dockerfile', $match['message']);
        $this->assertStringContainsString('the missing tools', $match['message']);
        $this->assertStringNotContainsString('Name an image', $match['message']);
    }

    /** A Lovable project: Bun builds better-sqlite3 9.6.0 for Node 26, which has no prebuild and no Python. */
    public function test_a_native_addon_bun_cannot_build_points_at_the_bun_lockfile(): void
    {
        $output = "bun install v1.4.5 (a7733435c)\n"
            . "prebuild-install warn install No prebuilt binaries found (target=26.3.0 runtime=node arch=x64 libc= platform=linux)\n"
            . "gyp info using node@26.3.0 | linux | x64\n"
            . "gyp ERR! find Python\n"
            . "gyp ERR! stack Error: Could not find any Python installation to use\n"
            . 'error: install script from "better-sqlite3" exited with 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('bun-native-addon-failed', $match['rule']);
        $this->assertStringContainsString('better-sqlite3', $match['message']);
        $this->assertStringContainsString('Node 26', $match['message']);
        $this->assertStringContainsString('delete bun.lockb', $match['message']);
    }

    /** With a toolchain present the addon fails on Node 26's V8 headers instead; still Bun's build. */
    public function test_a_native_addon_that_does_not_compile_under_bun_is_the_same_answer(): void
    {
        $output = "gyp info using node@26.3.0 | linux | x64\n"
            . "./src/util/binder.lzz:126:75: error: no matching function for call to 'v8::Object::HasOwnProperty'\n"
            . "gyp ERR! node -v v26.3.0\n"
            . 'error: install script from "better-sqlite3" exited with 1';

        $this->assertSame('bun-native-addon-failed', DeployFailureExplainer::match($output)['rule']);
    }

    /** A Bun install script that is not a native build is left to the other rules. */
    public function test_a_bun_install_script_without_node_gyp_is_not_a_native_addon(): void
    {
        $output = "postinstall: Error: Region is missing\n"
            . 'error: install script from "keystone" exited with 1';

        $this->assertNotSame('bun-native-addon-failed', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** React-Messenger-Clone (react-scripts 3.4.3) on Node 22. */
    public function test_webpack4_on_openssl3_is_named(): void
    {
        $output = "Error: error:0308010C:digital envelope routines::unsupported\n"
            . "    at module.exports (/app/node_modules/webpack/lib/util/createHash.js:135:53)\n"
            . "  code: 'ERR_OSSL_EVP_UNSUPPORTED'\n"
            . "Node.js v22.23.3\nerror Command failed with exit code 1.";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('webpack4-openssl-unsupported', $match['rule']);
        $this->assertStringContainsString('webpack 4', $match['message']);
    }

    /**
     * The Vite host compile of github.com/perdana5758/x-lizard-password-manager: the config imports the Vite React
     * plugin, which no dependency field declares, so the install never had it to install.
     */
    public function test_a_config_importing_an_undeclared_package_names_the_package_and_the_file(): void
    {
        $output = "added 17 packages in 5s\n"
            . "failed to load config from /app/vite.config.ts\n"
            . "error during build:\n"
            . "Error [ERR_MODULE_NOT_FOUND]: Cannot find package '@vitejs/plugin-react' imported from "
            . "/app/vite.config.ts.timestamp-1795256912895-18349d4270a8b.mjs\n"
            . "    at Object.getPackageJSONURL (node:internal/modules/package_json_reader:314:9)\n"
            . "    at packageResolve (node:internal/modules/esm/resolve:772:81)";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('undeclared-package-import', $match['rule']);
        $this->assertSame(
            'The project imports `@vitejs/plugin-react` in `vite.config.ts`, but nothing installed provides it — '
            .'usually because package.json does not declare it. Add it to package.json (devDependencies for a '
            .'build-only tool), commit package.json and the lockfile, and deploy again: '
            .'`npm install --save-dev @vitejs/plugin-react`.',
            $match['message']
        );
    }

    /**
     * The deploy path itself ({@see \App\System\Project\Deployment\DeploymentWorkflow}): the region
     * FailureOutput selects from the host build's stderr has to keep the sentence's own line, or the customer gets the
     * stack instead of the explanation.
     */
    public function test_the_region_the_deploy_reports_from_keeps_the_import_line(): void
    {
        $stderr = "Deploy started (source: git, repo: https://github.com/perdana5758/x-lizard-password-manager)\n"
            ."Repository inspected from its file list: deploys as Vite (vite).\n"
            ."Starting stage: running\n"
            ."Detected project type: Vite\n"
            ."Fetching base image nginx:alpine\n"
            ."Pulled base image nginx:alpine\n"
            ."Compiling static assets on host\n"
            ."Host build image: node:22-bookworm-slim\n"
            ."added 17 packages in 5s\n"
            ."failed to load config from /app/vite.config.ts\n"
            ."error during build:\n"
            ."Error [ERR_MODULE_NOT_FOUND]: Cannot find package '@vitejs/plugin-react' imported from "
            ."/app/vite.config.ts.timestamp-1795256912895-18349d4270a8b.mjs\n"
            ."    at Object.getPackageJSONURL (node:internal/modules/package_json_reader:314:9)\n"
            ."    at packageResolve (node:internal/modules/esm/resolve:772:81)\n"
            ."    at moduleResolve (node:internal/modules/esm/resolve:859:18)\n";

        $region = FailureOutput::select($stderr);

        $this->assertStringContainsString('imported from', $region);
        $this->assertStringStartsWith(
            'The project imports `@vitejs/plugin-react` in `vite.config.ts`',
            (string) DeployFailureExplainer::explain($region)
        );
    }

    /** A build script's own import, and the path is cut to its name so no account or checkout path is quoted. */
    public function test_a_build_script_import_is_named_by_its_basename(): void
    {
        $output = 'Error [ERR_MODULE_NOT_FOUND]: Cannot find package \'esbuild-register\' imported from '
            .'/home/carol/project/scripts/build.mjs';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('undeclared-package-import', $match['rule']);
        $this->assertStringContainsString('`esbuild-register` in `build.mjs`', $match['message']);
        $this->assertStringNotContainsString('/home/carol', $match['message']);
    }

    /** The CommonJS wording stays with the runtime rule, which says the install may have been incomplete. */
    public function test_the_commonjs_wording_stays_with_the_runtime_rule(): void
    {
        $output = "node:internal/modules/cjs/loader:1215\n  code: 'MODULE_NOT_FOUND'\n"
            . "Error: Cannot find package 'express'\n"
            . '    at Module._resolveFilename (node:internal/modules/cjs/loader:1215:15)';

        $this->assertSame('missing-package-at-runtime', DeployFailureExplainer::match($output)['rule']);
    }

    /** It outranks the generic build failure, being the more specific answer. */
    public function test_it_wins_over_the_generic_build_rule(): void
    {
        $output = "gyp ERR! stack Error: not found: make\n"
            . "gyp ERR! not ok\n"
            . 'ERROR: process "/bin/sh -c pnpm install" did not complete successfully: exit code: 1';

        $this->assertSame('native-build-toolchain-missing', DeployFailureExplainer::match($output)['rule']);
    }

    /** A bare `gyp ERR!` is any node-gyp failure, not proof the toolchain is missing. */
    public function test_a_gyp_failure_without_toolchain_evidence_is_not_a_missing_toolchain(): void
    {
        $output = "gyp ERR! not ok\n"
            . 'ERROR: process "/bin/sh -c pnpm install" did not complete successfully: exit code: 1';

        $this->assertNotSame('native-build-toolchain-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * wud: Python and g++ were installed, but the build could not reach
     * unofficial-builds.nodejs.org for the Node headers.
     */
    public function test_a_failed_headers_download_is_not_a_missing_toolchain(): void
    {
        $output = "#8 12.98 (13/30) Installing musl-dev (1.2.6-r2)\n"
            . "#17 29.45 npm error gyp info find Python using Python version 3.14.7 found at \"/usr/bin/python3\"\n"
            . "#17 29.45 npm error gyp http GET https://unofficial-builds.nodejs.org/download/release/v24.21.0/node-v24.21.0-headers.tar.gz\n"
            . "#17 29.45 npm error gyp ERR! stack ConnectTimeoutError: Connect Timeout Error (attempted addresses: " . TestNetwork::public(129) . ":443, timeout: 10000ms)\n"
            . '#17 ERROR: process "/bin/sh -c npm ci" did not complete successfully: exit code: 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-headers-download-failed', $match['rule']);
        $this->assertStringContainsString('node-v24.21.0-headers.tar.gz', $match['message']);
        $this->assertStringContainsString('ConnectTimeoutError', $match['message']);
        $this->assertStringNotContainsString('no Python or C toolchain', $match['message']);
    }

    /** The other ways node's fetch reports an unreachable host. */
    public function test_other_network_errors_from_node_gyp_are_a_failed_download(): void
    {
        foreach ([
            'gyp ERR! stack FetchError: request to https://nodejs.org/x failed, reason: getaddrinfo EAI_AGAIN nodejs.org',
            'gyp ERR! stack Error: read ECONNRESET',
            'gyp ERR! stack Error: connect ETIMEDOUT ' . TestNetwork::public(46) . ':443',
        ] as $line) {
            $this->assertSame('native-build-headers-download-failed', DeployFailureExplainer::match($line)['rule'], $line);
        }
    }

    /**
     * prompts.chat on Next.js 16 (Turbopack): one Google Fonts family did not download, and each of its font files became a
     * module Next.js could not resolve.
     */
    public function test_a_failed_google_fonts_download_under_turbopack_is_a_network_failure(): void
    {
        $output = "#15 116.9 Error while requesting resource\n"
            . "#15 116.9 There was an issue establishing a connection while requesting https://fonts.gstatic.com/s/notosansarabic/v33/a.woff2\n"
            . "#15 116.9 Module not found: Can't resolve '@vercel/turbopack-next/internal/font/google/font'\n"
            . "#15 116.9 - next/font/google queries have exactly one entry\n"
            . "#15 116.9 Import trace:\n"
            . "#15 116.9   Server Component:\n"
            . "#15 116.9     [next]/internal/font/google/noto_sans_arabic_6296071f.module.css\n"
            . "#15 116.9     ./src/app/layout.tsx\n"
            . "#15 116.9 https://nextjs.org/docs/messages/module-not-found\n"
            . "#15 116.9     at <unknown> ([next]/internal/font/google/noto_sans_arabic_6296071f.module.css:9:9)\n"
            . "#15 116.9     at <unknown> ([next]/internal/font/google/noto_sans_arabic_6296071f.module.css:19:9)\n"
            . '#15 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('google-fonts-download-failed', $match['rule']);
        $this->assertStringContainsString('(Noto Sans Arabic)', $match['message']);
        $this->assertStringContainsString('next/font/local', $match['message']);
    }

    /** The tail Monitoring keeps may hold only the stack lines, without the `Can't resolve` line. */
    public function test_the_turbopack_font_stack_alone_is_a_failed_google_fonts_download(): void
    {
        $output = "#15 116.9     at <unknown> ([next]/internal/font/google/inter_59dee874.module.css:9:9)\n"
            . "#15 116.9     at <unknown> (https://nextjs.org/docs/messages/module-not-found)\n"
            . "#15 116.9     at <unknown> ([next]/internal/font/google/geist_mono_8d43a2aa.module.css:19:9)\n"
            . '#15 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('google-fonts-download-failed', $match['rule']);
        $this->assertStringContainsString('(Inter, Geist Mono)', $match['message']);
    }

    /** Webpack builds (Next.js 13 to 15) word it themselves. */
    public function test_a_failed_google_fonts_download_under_webpack_is_a_network_failure(): void
    {
        foreach ([
            "`next/font` error:\nFailed to fetch font `Inter`.\nURL: https://fonts.googleapis.com/css2?family=Inter\n\nPlease check if the network is available.",
            "`next/font` error:\nFailed to fetch `Roboto Mono` from Google Fonts.",
        ] as $output) {
            $match = DeployFailureExplainer::match($output."\n> Build failed because of webpack errors");

            $this->assertSame('google-fonts-download-failed', $match['rule'], $output);
        }
        $this->assertStringContainsString('(Roboto Mono)', DeployFailureExplainer::match("Failed to fetch `Roboto Mono` from Google Fonts.")['message']);
    }

    /** A module of the project's own that does not resolve is not a font download. */
    public function test_an_unresolved_project_module_is_not_a_failed_font_download(): void
    {
        $output = "Module not found: Can't resolve '@/components/missing'\n"
            . "    at <unknown> (./src/app/layout.tsx:3:1)\n"
            . '#15 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1';

        $this->assertNotSame('google-fonts-download-failed', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** make running without a compiler is the missing toolchain. */
    public function test_a_missing_compiler_under_node_gyp_is_explained(): void
    {
        $output = "gyp info spawn make\n"
            . "make: g++: No such file or directory\n"
            . "gyp ERR! build error\n"
            . 'gyp ERR! stack Error: `make` failed with exit code: 2';

        $this->assertSame('native-build-toolchain-missing', DeployFailureExplainer::match($output)['rule']);
    }

    /**
     * keystone: pnpm echoes every install script's command line, including a
     * native build that fell back to a prebuilt binary. The failure was the
     * project's own postinstall, and the echo must not be blamed for it.
     */
    public function test_an_echoed_node_gyp_command_is_not_a_missing_toolchain(): void
    {
        $output = "#12 5.1 node_modules/better-sqlite3 install\$ prebuild-install || node-gyp rebuild --release\n"
            . "#12 7.4 node_modules/better-sqlite3 install: Done\n"
            . "#12 9.0 . postinstall\$ keystone postinstall\n"
            . "#12 9.8 . postinstall: Error: Region is missing\n"
            . "#12 9.9 . postinstall: Failed\n"
            . '#12 ERROR: process "/bin/sh -c pnpm install" did not complete successfully: exit code: 1';

        $this->assertNotSame('native-build-toolchain-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * manim-video-generator: `npm ci` runs the `redis-memory-server` postinstall, whose make harness compiles the Redis modules
     * and needs `cmake` and `python3`, neither of which the image carries. The step printed the whole compile and then named
     * both missing tools.
     */
    public function test_a_source_build_that_names_cmake_and_python_as_missing_is_the_missing_toolchain(): void
    {
        $output = <<<'OUT'
#12 332.2 npm error     CC socket.o
#12 332.2 npm error     LINK redis-server
#12 332.2 npm error     INSTALL redis-check-aof
#12 332.2 npm error /usr/bin/bash: line 1: cmake: command not found
#12 332.2 npm error make[3]: *** [/app/node_modules/.cache/redis-memory-server/redis-a1b2.rules:17: /app/node_modules/.cache/redis-memory-server/redis-a1b2-x64-release/t-digest-c/Makefile] Error 127
#12 332.2 npm error deps/readies/mk/main:49: *** Cannot find python3 interpreter.
#12 332.2 npm error make: *** [Makefile:109: build] Error 1
#12 ERROR: process "/bin/sh -c npm install -g motia@latest &&     npm ci --omit=dev" did not complete successfully: exit code: 1
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-toolchain-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('compiled during install', $match['message'] ?? '');
        $this->assertStringContainsString('CMake', $match['message'] ?? '');
    }

    /** node-gyp itself absent from the image is still the missing toolchain. */
    public function test_a_missing_node_gyp_binary_is_explained(): void
    {
        $output = "better-sqlite3 install\$ node-gyp rebuild\n"
            . "sh: 1: node-gyp: not found\n"
            . '[ELIFECYCLE] Command failed with exit code 127.';

        $this->assertSame('native-build-toolchain-missing', DeployFailureExplainer::match($output)['rule']);
    }

    /**
     * Symfony's timeout text is the whole message: a quoted command line. These
     * are the two from the ToolJet clone and the jellyfin build.
     */
    public function test_a_clone_that_ran_out_of_time_is_named_as_such(): void
    {
        $output = "The process \"'sudo' 'docker' 'compose' '-f' '/opt/panelalpha/shared-hosting/users/rp098/docker-compose.yml' "
            . "'exec' '-T' 'dind' 'su' '-s' '/bin/bash' 'rp098' '-c' 'env' 'GIT_TERMINAL_PROMPT=0' 'git' '-c' "
            . "'safe.directory=/home/rp098/project' 'clone' '--depth=1' '--branch' 'main' "
            . "'https://github.com/ToolJet/ToolJet.git' '/home/rp098/project'\" exceeded the timeout of 600 seconds.";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('clone-timed-out', $match['rule'] ?? null);
        $this->assertStringStartsWith('The repository did not finish cloning within 10 minutes', $match['message']);
    }

    /** An upload unzip cannot read, as an empty empty.zip was refused; the quoted zipinfo text is claimed by no later rule. */
    public function test_an_archive_its_listing_tool_cannot_read_is_named_as_such(): void
    {
        $output = 'Could not read empty.zip: the file is empty, damaged or not a .zip archive. Create the .zip archive again and upload it. '
            . 'unzip said: [empty.zip] End-of-central-directory signature not found. Either this file is not a zipfile, or it '
            . 'constitutes one disk of a multi-part archive. zipinfo: cannot find zipfile directory in one of empty.zip or empty.zip.zip, '
            . 'and cannot find empty.zip.ZIP, period.';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('archive-unreadable', $match['rule'] ?? null);
        $this->assertStringStartsWith('The uploaded archive empty.zip could not be read: the file is empty, damaged or not a .zip archive, so nothing was unpacked.', $match['message']);
        $this->assertSame('archive-unreadable', DeployFailureExplainer::match(
            'Deploy failed: Could not read site.tar.gz: the file is empty, damaged or not a .tar.gz archive. Create the .tar.gz archive again and upload it.'
        )['rule'] ?? null);
    }

    /** A build that merely prints the sentence is not the refusal: only a line the engine's error starts is claimed. */
    public function test_a_build_line_quoting_the_unreadable_archive_sentence_is_not_the_refusal(): void
    {
        $output = "#9 1.267 Could not read app.zip: the file is empty, damaged or not a .zip archive.\n"
            . 'failed to solve: process "/bin/sh -c unzip app.zip" did not complete successfully: exit code: 9';

        $this->assertNotSame('archive-unreadable', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    public function test_a_build_that_ran_out_of_time_is_named_as_such(): void
    {
        $output = "The process \"'sudo' 'docker' 'compose' '-f' '/opt/panelalpha/shared-hosting/users/rp1/docker-compose.yml' "
            . "'exec' '-T' 'dind' 'su' '-s' '/bin/bash' 'rp1' '-c' 'docker' 'compose' '-p' 'project' "
            . "'up' '-d' '--remove-orphans' '--build'\" exceeded the timeout of 3600 seconds.";

        // As the deploy reports a start failure: the selected region, then the explainer.
        $match = DeployFailureExplainer::match(trim(FailureOutput::select($output)));

        $this->assertSame('build-timed-out', $match['rule'] ?? null);
        $this->assertStringStartsWith('Building and starting the application did not finish within 60 minutes', $match['message']);
    }

    public function test_any_other_step_that_ran_out_of_time_is_still_explained(): void
    {
        $match = DeployFailureExplainer::match("The process \"'sudo' 'docker' 'pull' 'redis:8'\" exceeded the timeout of 300 seconds.");

        $this->assertSame('step-timed-out', $match['rule'] ?? null);
        $this->assertSame('A deploy step did not finish within 5 minutes and was stopped. The full output is in the deploy log.', $match['message']);
    }

    /** The refusal of an upload with no file in it, as the deploy log ends with it; telemetry files it under its own rule. */
    public function test_an_empty_archive_is_named_as_such(): void
    {
        $output = "Copying the project archive my site.zip into the stage directory\n"
            . "Deploy failed: The archive my site.zip holds no files, so there is nothing to deploy. Upload a .zip or .tar.gz of the project's files and deploy again.";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('archive-empty', $match['rule'] ?? null);
        $this->assertSame(
            "The uploaded archive my site.zip holds no files: it is empty or has only folders in it, so nothing was unpacked and there is nothing to deploy. Upload a .zip or .tar.gz of the project's files and deploy again.",
            $match['message'] ?? null
        );
    }

    /** Anchored to the start of the line, as the engine's own error starts it: a build quoting the sentence is not this failure. */
    public function test_a_build_quoting_the_empty_archive_sentence_is_not_an_empty_archive(): void
    {
        $match = DeployFailureExplainer::match('#7 0.42 echo "The archive site.zip holds no files, so there is nothing to deploy."');

        $this->assertNotSame('archive-empty', $match['rule'] ?? null);
    }

    /**
     * A duplicate slug is invisible: PHP keeps the last one and the earlier
     * rule simply stops existing, with no error anywhere. `git-binary-missing`
     * was nearly given a second entry, which would have deleted the first.
     */
    public function test_no_rule_slug_is_declared_twice(): void
    {
        $source = file_get_contents(
            __DIR__ . '/../../../../../core/app/Lib/Deploy/DeployLog/DeployFailureExplainer.php'
        );
        $this->assertIsString($source);

        preg_match_all("/^\s+'([a-z0-9-]+)' => \[/m", $source, $matches);
        $declared = $matches[1];

        $this->assertSame(
            [],
            array_values(array_diff_assoc($declared, array_unique($declared))),
            'a duplicate slug silently replaces the rule above it'
        );
        $this->assertSame(count($declared), count(DeployFailureExplainer::ruleIds()));
    }

    /**
     * tine's failure, which named npm and nothing else. The image is picked
     * from what the project declares, so the reader needs to be told that is
     * what went wrong -- 149 s of build otherwise ends in a message about a
     * dependency.
     */
    public function test_a_missing_git_binary_is_explained(): void
    {
        $output = "npm error code 1\n"
            . "npm error syscall spawn git\n"
            . 'npm error git dep preparation failed';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('git-binary-missing', $match['rule']);
        $this->assertStringContainsString('git binary', $match['message']);
    }

    /** The shell's wording for the same thing, from a build script. */
    public function test_the_shells_wording_for_a_missing_git_is_explained(): void
    {
        $this->assertSame(
            'git-binary-missing',
            DeployFailureExplainer::match("/bin/sh: 1: git: not found\n")['rule']
        );
    }

    /**
     * saasyland's image build: git is installed, .git is not in the context, and the tanstack-start
     * output is reported together with an earlier host compile's missing-binary line.
     */
    public function test_a_build_that_reads_history_without_a_repository_is_explained(): void
    {
        $output = "#11 31.85 fatal: not a git repository (or any of the parent directories): .git\n"
            . "#11 44.08 Error: Command failed: git rev-parse --is-shallow-repository\n"
            . "#11 44.08 fatal: not a git repository (or any of the parent directories): .git\n"
            . "#11 44.08     at git (/app/src/lib/changelog.ts:50:66)\n"
            . "Error: Executable not found in \$PATH: \"git\"\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('git-repository-missing', $match['rule']);
        $this->assertStringContainsString('git: {history: full}', $match['message']);
    }

    /** A build that only prints git's complaint and fails for another reason is not explained by it. */
    public function test_a_printed_not_a_repository_line_alone_is_not_the_cause(): void
    {
        $match = DeployFailureExplainer::match(
            "fatal: not a git repository (or any of the parent directories): .git\n/bin/sh: 1: git: not found\n"
        );

        $this->assertSame('git-binary-missing', $match['rule']);
    }

    /** Bun's wording for a missing git, from `execFileSync('git', …)`. */
    public function test_buns_wording_for_a_missing_git_is_explained(): void
    {
        $this->assertSame(
            'git-binary-missing',
            DeployFailureExplainer::match("Error: Executable not found in \$PATH: \"git\"\n    at spawnSync (unknown)\n")['rule']
        );
    }

    /** An ordinary mention of git is not a missing binary. */
    public function test_a_build_that_merely_runs_git_does_not_match(): void
    {
        $match = DeployFailureExplainer::match('Cloning into \'app\'... git rev-parse HEAD');

        $this->assertNotSame('git-binary-missing', $match['rule'] ?? null);
    }

    /** A build that merely mentions Python is not a toolchain failure. */
    public function test_an_ordinary_python_mention_does_not_match(): void
    {
        $match = DeployFailureExplainer::match('Successfully installed Python packages');

        $this->assertNotSame('native-build-toolchain-missing', $match['rule'] ?? null);
    }

    /** Slugs are identifiers Monitoring reports: a rename splits that failure's history. */
    public function test_names_a_pinned_gradle_toolchain_and_an_android_build(): void
    {
        $toolchain = '> Cannot find a Java installation on your machine (Linux x86_64) matching: '
            . '{languageVersion=21, vendor=any vendor, implementation=vendor-specific}.';
        $this->assertSame('gradle-toolchain-missing', DeployFailureExplainer::match($toolchain)['rule'] ?? null);

        $android = '> SDK location not found. Define a valid SDK location with an ANDROID_HOME environment variable';
        $this->assertSame('android-sdk-missing', DeployFailureExplainer::match($android)['rule'] ?? null);
    }

    /**
     * Alfresco Community: Maven ran out of heap in the host build container (`Java heap space -> [Help 1]`); that wins over
     * the maven image's entrypoint warning, which prints before Maven starts.
     */
    public function test_explains_a_maven_java_heap_failure_not_the_entrypoint_warning(): void
    {
        $output = <<<'OUT'
Can not write to /root/.m2/copy_reference_file.log. Wrong volume permissions? Carrying on ...
mkdir: cannot create directory ‘/root’: Permission denied
[INFO] Scanning for projects...
[INFO] ------------------------------------------------------------------------
[INFO] Reactor Summary for Alfresco Community Repo Parent 26.3.0.48-SNAPSHOT:
[INFO]
[INFO] Alfresco Community Repo Parent ..................... SUCCESS [ 50.360 s]
[INFO] Alfresco Core ...................................... SUCCESS [ 59.671 s]
[INFO] Alfresco Data Model ................................ SUCCESS [ 52.581 s]
[INFO] Alfresco Repository ................................ SKIPPED
[INFO] ------------------------------------------------------------------------
[INFO] BUILD SUCCESS
[INFO] ------------------------------------------------------------------------
[INFO] Total time:  07:34 min
[INFO] ------------------------------------------------------------------------
[ERROR] Java heap space -> [Help 1]
[ERROR]
[ERROR] To see the full stack trace of the errors, re-run Maven with the -e switch.
[ERROR] [Help 1] http://cwiki.apache.org/confluence/display/MAVEN/OutOfMemoryError
Deploy failed: Failed to start app: mkdir: cannot create directory ‘/root’: Permission denied
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('java-heap-space', $match['rule'] ?? null);
        $this->assertStringContainsString('heap', $match['message'] ?? '');
        $this->assertStringNotContainsString('/root', $match['message'] ?? '');
    }

    /**
     * The same failure, said by the JVM rather than by Maven: a Gradle build
     * dumps the stack, and that stack is the first thing in the log, not the
     * last.
     */
    #[DataProvider('javaHeapProvider')]
    public function test_recognises_each_way_a_java_build_says_it_ran_out_of_heap(string $output): void
    {
        $this->assertSame(
            'java-heap-space',
            DeployFailureExplainer::match($output)['rule'] ?? null
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function javaHeapProvider(): array
    {
        return [
            'jvm stack trace' => ["Exception in thread \"main\" java.lang.OutOfMemoryError: Java heap space\n\tat java.base/java.util.Arrays.copyOf(Arrays.java:3537)"],
            'maven help url' => ['[ERROR] Java heap space -> [Help 1]'],
            'gradle daemon cannot start' => ['There is insufficient memory for the Java Runtime Environment to continue.'],
        ];
    }

    /**
     * A cgroup OOM and a heap exhaustion in one log is the heap that has to
     * win: they have different fixes, and the specific one is the useful one.
     */
    public function test_the_heap_rule_outranks_the_generic_out_of_memory_rule(): void
    {
        $output = "java.lang.OutOfMemoryError: Java heap space\n"
            . 'runc: process exited: signal: killed, exit code: 137';

        $this->assertSame('java-heap-space', DeployFailureExplainer::match($output)['rule']);
    }

    /**
     * The same shape for V8: the Node form carries no exit 137 and no `Killed`, and the answer is the engine's heap cap,
     * not "needs more RAM than the plan allows". dub's deploy reports exactly this.
     */
    #[DataProvider('nodeHeapProvider')]
    public function test_recognises_each_way_a_node_build_says_it_ran_out_of_heap(string $output): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('node-heap-space', $match['rule'] ?? null);
        $this->assertStringContainsString('heap', $match['message'] ?? '');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nodeHeapProvider(): array
    {
        return [
            'capped, at the wall' => ["FATAL ERROR: Reached heap limit Allocation failed - JavaScript heap out of memory"],
            'uncapped, mark-compacts' => ["FATAL ERROR: Ineffective mark-compacts near heap limit Allocation failed - JavaScript heap out of memory"],
            'npm lifecycle wrapper' => ["npm error command sh -c next build\nFATAL ERROR: Ineffective mark-compacts near heap limit Allocation failed - JavaScript heap out of memory"],
        ];
    }

    /**
     * A host build's heap is the engine's: sized from the host build
     * container, whose raw output carries no BuildKit prefix.
     */
    public function test_a_host_build_out_of_heap_is_the_engines_limit(): void
    {
        $output = "> next build\n\n<--- Last few GCs --->\n\n"
            . "FATAL ERROR: Reached heap limit Allocation failed - JavaScript heap out of memory";

        $message = DeployFailureExplainer::match($output)['message'] ?? '';

        $this->assertStringContainsString('engine limit, not the plan', $message);
    }

    /**
     * ansvisor/ansvisor: `RUN npm run build` in the project's own Dockerfile,
     * Next.js's type check out of heap at about 4 GB. The engine sets no heap
     * for an image build's RUN step and holds the build to the project's
     * memory limit, so "an engine limit, not the plan" sent the user the
     * wrong way.
     */
    public function test_an_image_build_out_of_node_default_heap_is_not_called_an_engine_limit(): void
    {
        $output = "#23 [web builder 4/4] RUN npm run build\n"
            . "#23 121.2   Running TypeScript ...\n"
            . "#23 303.9 <--- Last few GCs --->\n"
            . "#23 303.9 [154:0x7aa45bc7b650]   175641 ms: Mark-Compact 4029.4 (4129.5) -> 4014.1 (4130.3) MB, 2925.80 / 0.00 ms  (average mu = 0.081, current mu = 0.031) allocation failure; scavenge might not succeed\n"
            . "#23 303.9 FATAL ERROR: Ineffective mark-compacts near heap limit Allocation failed - JavaScript heap out of memory\n"
            . "#23 312.6 Failed to type check.\n"
            . "#23 ERROR: process \"/bin/sh -c npm run build\" did not complete successfully: exit code: 1\n"
            . 'Dockerfile:22';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('node-heap-space', $match['rule'] ?? null);
        $this->assertStringNotContainsString('engine limit', $match['message']);
        $this->assertStringContainsString('Node\'s default of about 4 GB', $match['message']);
        $this->assertStringContainsString('project\'s memory limit', $match['message']);
        $this->assertStringContainsString('--max-old-space-size', $match['message']);
    }

    /**
     * RandyChen1985/nanzi-ai-agent-platform: the Dockerfile's own
     * `NODE_OPTIONS="--max-old-space-size=4096" npx vite build`, through the
     * region a real deploy hands the explainer. That region starts at V8's
     * report (FailureOutput::stepCause()), so the RUN line naming the cap is
     * not in it: the sentence has to hold whether the build set a cap or not.
     */
    public function test_an_image_build_that_sets_its_own_heap_cap_gets_the_image_build_sentence(): void
    {
        $stderr = "#14 [frontend-builder 6/6] RUN if [ \"0\" = \"1\" ]; then echo prebuilt; else NODE_OPTIONS=\"--max-old-space-size=4096\" VITE_APP_VERSION=\"dev\" npx vite build; fi\n"
            . "#14 328.5 \u{2713} 11989 modules transformed.\n"
            . "#14 351.6 rendering chunks...\n"
            . "#14 386.9\n"
            . "#14 386.9 <--- Last few GCs --->\n"
            . "#14 386.9 [76:0x257df1c0]   382527 ms: Scavenge (reduce) 3986.5 (4132.1) -> 3986.3 (4132.1) MB, 7.74 / 0.00 ms  (average mu = 0.160, current mu = 0.100) allocation failure;\n"
            . "#14 386.9 FATAL ERROR: Ineffective mark-compacts near heap limit Allocation failed - JavaScript heap out of memory\n"
            . "#14 386.9 ----- Native stack trace -----\n"
            . "#14 386.9  1: 0xb78db3 node::OOMErrorHandler(char const*, v8::OOMDetails const&) [node]\n"
            . "#14 ERROR: process \"/bin/sh -c if [ \\\"0\\\" = \\\"1\\\" ]; then echo prebuilt; else NODE_OPTIONS=\\\"--max-old-space-size=4096\\\" npx vite build; fi\" did not complete successfully: exit code: 134\n"
            . 'ERROR: failed to solve: process "/bin/sh -c ..." did not complete successfully: exit code: 134';

        $match = DeployFailureExplainer::match(FailureOutput::fromStreams($stderr, ''));

        $this->assertSame('node-heap-space', $match['rule'] ?? null);
        $this->assertStringContainsString('project\'s image ran out of heap', $match['message']);
        $this->assertStringContainsString('--max-old-space-size the build sets', $match['message']);
        $this->assertStringNotContainsString('engine limit', $match['message']);
    }

    /**
     * A Node heap failure that also names the kernel needs the heap to win,
     * exactly as the Java one does.
     */
    public function test_the_node_heap_rule_outranks_the_generic_out_of_memory_rule(): void
    {
        $output = "web:build: FATAL ERROR: Ineffective mark-compacts near heap limit Allocation failed - JavaScript heap out of memory\n"
            . 'Deploy failed: Failed to start app: Killed (exit code: 137)';

        $this->assertSame('node-heap-space', DeployFailureExplainer::match($output)['rule']);
    }

    /**
     * Composer changed its wording. Dreeve failed on the newer phrasing and
     * came back as `deploy_failed` -- the "nothing matched" code -- while the
     * engine's own PhpExtensionAvailability quotes that exact sentence as the
     * one it expects to see.
     */
    public function test_a_missing_extension_is_recognised_in_both_composer_phrasings(): void
    {
        $modern = 'Root composer.json requires PHP extension ext-zstd * but it is missing from your system.';
        $older = 'Root composer.json requires ext-zstd * -> it is missing from your system.';

        foreach ([$modern, $older] as $output) {
            $match = DeployFailureExplainer::match($output);

            $this->assertSame('php-extension-missing', $match['rule'] ?? null, $output);
            $this->assertStringContainsString('zstd', $match['message'] ?? '');
        }
    }

    /**
     * farmOS: every drupal/* requirement is unknown because the repo is a
     * Drupal profile with no packages.drupal.org. That is not a version conflict.
     */
    public function test_a_package_no_repository_has_is_not_called_a_conflict(): void
    {
        $output = "No composer.lock file present. Updating dependencies to latest instead of installing from lock file.\n"
            . "Loading composer repositories with package information\nUpdating dependencies\n"
            . "Your requirements could not be resolved to an installable set of packages.\n"
            . "  Problem 1\n    - Root composer.json requires drupal/admin_toolbar, it could not be found in any version, there may be a typo in the package name.\n"
            . "  Problem 2\n    - Root composer.json requires drupal/config_update, it could not be found in any version, there may be a typo in the package name.\n"
            . "  Problem 3\n    - Root composer.json requires drupal/consumers ^1.22, it could not be found in any version, there may be a typo in the package name.\n"
            . "  Problem 4\n    - Root composer.json requires drupal/token, it could not be found in any version, there may be a typo in the package name.\n"
            . "  Problem 5\n    - Root composer.json requires drupal/token, it could not be found in any version, there may be a typo in the package name.\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('composer-package-not-found', $match['rule'] ?? null);
        $this->assertStringContainsString(
            '4 packages this project requires (drupal/admin_toolbar, drupal/config_update, drupal/consumers and 1 more)',
            $match['message'] ?? ''
        );
        $this->assertStringNotContainsString('installed together', $match['message'] ?? '');
    }

    public function test_a_real_conflict_is_still_composer_unresolvable(): void
    {
        $output = "Your requirements could not be resolved to an installable set of packages.\n"
            . "  Problem 1\n    - Root composer.json requires acme/a ^2.0 -> satisfiable by acme/a[2.0.0].\n"
            . "    - acme/a 2.0.0 requires acme/b ^1.0 -> found acme/b[2.0.0] but it does not match the constraint.\n";

        $this->assertSame('composer-unresolvable', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    public function test_a_single_unknown_package_is_named(): void
    {
        $match = DeployFailureExplainer::match(
            '- Root composer.json requires acme/privat3, it could not be found in any version, there may be a typo in the package name.'
        );

        $this->assertStringContainsString('could not find a package this project requires (acme/privat3)', $match['message'] ?? '');
    }

    /**
     * ActivityWatch: a Poetry application, not a package, so pip cannot have
     * poetry-core build a wheel of it. A project the engine does not detect as
     * one still gets the sentence rather than the raw metadata dump.
     */
    public function test_it_explains_a_poetry_project_that_is_not_a_package(): void
    {
        $output = <<<'OUT'
Preparing metadata (pyproject.toml): started
Preparing metadata (pyproject.toml): finished with status 'error'
  error: subprocess-exited-with-error
  × Preparing metadata (pyproject.toml) did not run successfully.
  │ RuntimeError: Building a package is not possible in non-package mode.
  error: metadata-generation-failed
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('python-non-package-poetry', $match['rule'] ?? null);
        $this->assertStringContainsString('Poetry application', $match['message'] ?? '');
        // The specific rule has to beat the generic exit-code fallback.
        $this->assertStringContainsString('no-root', $match['message'] ?? '');
    }

    /**
     * A compose that builds the app image to a local tag that a sibling references makes `docker compose up` pull that tag
     * first, which fails harmlessly before the build. Limbas then dies on a missing entrypoint, and that is the cause.
     */
    public function test_a_missing_entrypoint_wins_over_the_benign_local_build_pull(): void
    {
        $output = <<<'OUT'
 limbas-local Pulling
 limbas-local Warning  failed to resolve reference "docker.io/library/limbas-local:latest": docker.io/library/limbas-local:latest: not found
#1 [internal] load build definition from panelalpha.Dockerfile
#8 naming to docker.io/library/limbas-local:latest done
 Container limbas-app  Created
 Container limbas-app  Starting
Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime create failed: runc create failed: unable to start container process: exec: "docker-entrypoint.sh": executable file not found in $PATH: unknown
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('container-entrypoint-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('docker-entrypoint.sh', $match['message'] ?? '');
        $this->assertStringNotContainsString('base image', (string) DeployFailureExplainer::explain($output));
    }

    /** BuildKit's warning about its own missing git is no container start, so the failed FROM it printed beside is the cause. */
    public function test_buildkit_git_warning_leaves_a_missing_base_image_to_its_own_rule(): void
    {
        $output = self::BUILDKIT_GIT_WARNING . "\n"
            . 'failed to solve: dockerfile/ubuntu: failed to resolve source metadata for docker.io/dockerfile/ubuntu:latest: '
            . 'docker.io/dockerfile/ubuntu:latest: not found';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-not-found', $match['rule'] ?? null);
        $this->assertStringContainsString('The base image dockerfile/ubuntu:latest could not be downloaded', $match['message']);
        $this->assertStringContainsString('does not exist', $match['message']);
        $this->assertStringNotContainsString('entrypoint', $match['message']);
    }

    /**
     * github.com/nhost/nhost on Engine 2.3.0: `go mod download` went to github.com/nhost/be's repository (no proxy serves
     * it) in golang:1.27-alpine, which has no git, and the line was read as the container's missing entrypoint.
     */
    public function test_go_fetching_a_module_without_git_is_not_a_missing_entrypoint(): void
    {
        $output = "Host build image: golang:1.27-alpine\n"
            . 'go: github.com/nhost/be@v0.0.0-20261029102846-fa942b9f3f1e: unable to resolve git version: '
            . 'failed to execute git version: exec: "git": executable file not found in $PATH';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('go-module-needs-git', $match['rule'] ?? null);
        $this->assertStringContainsString('the module `github.com/nhost/be`', $match['message']);
        $this->assertStringContainsString('go mod vendor', $match['message']);
        $this->assertStringNotContainsString('entrypoint', $match['message']);
    }

    /** With `-mod=mod` cmd/go names the importing file instead of the module, and older Go says `missing Git command`. */
    public function test_go_fetching_a_module_without_git_is_named_without_the_module_too(): void
    {
        $byFile = 'cli/cmd/config/validate.go:12:2: unable to resolve git version: failed to execute git version: '
            . 'exec: "git": executable file not found in $PATH';
        $older = 'go: example.com/private/lib@v1.2.0: missing Git command. See https://golang.org/s/gogetcmd';

        $this->assertSame('go-module-needs-git', DeployFailureExplainer::match($byFile)['rule'] ?? null);
        $this->assertStringContainsString('fetch a module straight', DeployFailureExplainer::match($byFile)['message'] ?? '');
        $this->assertSame('go-module-needs-git', DeployFailureExplainer::match($older)['rule'] ?? null);
    }

    public function test_a_container_whose_entrypoint_is_missing_is_still_named_after_it(): void
    {
        $output = 'Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime '
            . 'create failed: runc create failed: unable to start container process: error during container init: '
            . 'exec: "watchmedo": executable file not found in $PATH';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('container-entrypoint-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('its entrypoint (watchmedo)', $match['message']);
    }

    public function test_buildkit_git_warning_leaves_an_unreachable_registry_to_its_own_rule(): void
    {
        $output = self::BUILDKIT_GIT_WARNING . "\n"
            . 'failed to solve: ghcr.io/arran4/gobookmarks:latest: failed to resolve source metadata for '
            . 'ghcr.io/arran4/gobookmarks:latest: failed to do request: Head "https://ghcr.io/v2/arran4/gobookmarks/manifests/latest": '
            . 'dial tcp ' . TestNetwork::public(34) . ':443: i/o timeout';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('The base image ghcr.io/arran4/gobookmarks:latest could not be downloaded', $match['message']);
        $this->assertStringContainsString('could not be reached', $match['message']);
    }

    /** BuildKit fails on the registry token before it resolves anything; the token URL names the image. */
    public function test_a_registry_token_that_could_not_be_fetched_names_the_image_and_the_unreachable_registry(): void
    {
        $ghcr = TestNetwork::public(34);
        $output = <<<OUT
#5 ERROR: failed to authorize: failed to fetch anonymous token: Get "https://ghcr.io/token?scope=repository%3Aastral-sh%2Fuv%3Apull&service=ghcr.io": dial tcp {$ghcr}:443: i/o timeout
------
 > [internal] load metadata for ghcr.io/astral-sh/uv:0.13.7:
------
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in \$PATH
failed to solve: failed to fetch anonymous token: Get "https://ghcr.io/token?scope=repository%3Aastral-sh%2Fuv%3Apull&service=ghcr.io": dial tcp {$ghcr}:443: i/o timeout
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringStartsWith('The base image ghcr.io/astral-sh/uv:0.13.7 could not be downloaded: its registry could not be reached', $match['message']);
    }

    public function test_a_docker_hub_token_scope_names_the_hub_image(): void
    {
        $output = 'failed to solve: failed to fetch anonymous token: Get "https://auth.docker.io/token?scope=repository%3Alibrary%2Fnginx%3Apull'
            . '&service=registry.docker.io": dial tcp: lookup auth.docker.io: i/o timeout';

        $this->assertStringStartsWith(
            'The base image nginx could not be downloaded: its registry could not be reached',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /**
     * ihpdc/xingchenbaohuo-pdc: `FROM ${NODE_IMAGE}` defaults to DaoCloud's public Docker Hub cache, which answered too late
     * from this server. A registry that timed out is no private network's, so it gets the mirror advice, not that one.
     */
    public function test_a_registry_that_timed_out_points_at_a_slow_mirror_not_a_private_network(): void
    {
        $output = <<<'OUT'
Starting application (docker compose build, then up -d)
Image project-app Building
#1 reading from stdin 498B done
#2 DONE 0.1s
#3 ERROR: failed to do request: Head "https://docker.m.daocloud.io/v2/library/node/manifests/20-alpine": net/http: TLS handshake timeout
------
> [internal] load metadata for docker.m.daocloud.io/library/node:20-alpine:
------
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile:7
--------------------
5 |     # 构建时传 --build-arg NODE_IMAGE=node:20-alpine 即可。
6 |     ARG NODE_IMAGE=docker.m.daocloud.io/library/node:20-alpine
7 | >>> FROM ${NODE_IMAGE}
8 |
9 |     # 时区：装 tzdata 并设 TZ，保证日志/定时任务（领取时间、重启计划）按北京时间走
--------------------
failed to solve: docker.m.daocloud.io/library/node:20-alpine: failed to resolve source metadata for docker.m.daocloud.io/library/node:20-alpine: failed to do request: Head "https://docker.m.daocloud.io/v2/library/node/manifests/20-alpine": net/http: TLS handshake timeout
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertSame(
            'The base image docker.m.daocloud.io/library/node:20-alpine could not be downloaded: its registry could not be '
                .'reached in time, as it did not answer this server before the connection timed out. A registry mirror run '
                .'for another region can be slow or blocked from here, so name the upstream image instead, or deploy again.',
            $match['message'] ?? null
        );
    }

    #[DataProvider('registriesNeverReached')]
    public function test_a_registry_that_was_never_reached_keeps_the_private_network_advice(string $error): void
    {
        $match = DeployFailureExplainer::match(
            'failed to solve: registry.corp.example/base:1: failed to resolve source metadata for registry.corp.example/base:1: '
            .'failed to do request: Head "https://registry.corp.example/v2/base/manifests/1": '.$error
        );

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('only exists on the project\'s own network or CI', $match['message'] ?? '');
        $this->assertStringNotContainsString('mirror', $match['message'] ?? '');
    }

    /** @return array<string, array{string}> */
    public static function registriesNeverReached(): array
    {
        return [
            'private address' => ['dial tcp '.TestNetwork::PRIVATE_10.':443: i/o timeout'],
            'firewalled public address' => ['dial tcp '.TestNetwork::DOCUMENTATION_3.':443: i/o timeout'],
            'deadline only' => ['context deadline exceeded'],
        ];
    }

    public function test_a_real_entrypoint_failure_after_buildkit_git_warning_is_still_named(): void
    {
        $output = self::BUILDKIT_GIT_WARNING . "\n"
            . 'Error response from daemon: failed to create task for container: OCI runtime create failed: runc create failed: '
            . 'unable to start container process: exec: "/app/server": executable file not found in $PATH: unknown';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('container-entrypoint-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('its entrypoint (/app/server)', $match['message']);
    }

    /** agentboard: an image with git and no `.git`; bun reports the failed `git config core.hooksPath` as 128. */
    public function test_a_prepare_script_that_could_not_write_git_hooks_is_explained(): void
    {
        $output = "#10 [stage-0 6/9] RUN HUSKY=0 LEFTHOOK=0 CI=1 bun install\n"
            ."#10 32.79 \$ git config core.hooksPath .githooks\n"
            ."#10 32.83 fatal: not in a git directory\n"
            ."#10 32.83 error: prepare script from \"agentboard\" exited with 128\n"
            .'#10 ERROR: process "/bin/sh -c HUSKY=0 LEFTHOOK=0 CI=1 bun install" did not complete successfully: exit code: 128';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('prepare-script-failed', $match['rule'] ?? null);
        $this->assertStringContainsString('no git repository', $match['message']);
    }

    public function test_a_build_step_missing_git_is_a_failed_build_not_an_entrypoint(): void
    {
        $output = "#12 7.068 . prepare\$ lefthook install\n"
            . "#12 7.238 . prepare: │  Error: exec: \"git\": executable file not found in \$PATH\n"
            . "#12 ERROR: process \"/bin/sh -c pnpm install --frozen-lockfile\" did not complete successfully: exit code: 1\n"
            . self::BUILDKIT_GIT_WARNING . "\n"
            . 'failed to solve: process "/bin/sh -c pnpm install --frozen-lockfile" did not complete successfully: exit code: 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertNotSame('container-entrypoint-missing', $match['rule'] ?? null);
        $this->assertStringNotContainsString('entrypoint', $match['message'] ?? '');
    }

    public function test_a_bind_source_file_missing_from_the_repository_is_named(): void
    {
        $output = 'Error response from daemon: invalid mount config for type "bind": '
            . 'bind source path does not exist: /home/acct/project/config/local_config.rb';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('bind-source-missing', $match['rule'] ?? null);
        $this->assertStringStartsWith('The compose file binds `config/local_config.rb`, which is not in the repository.', $match['message']);
    }

    public function test_buildkit_git_warning_alone_names_no_entrypoint(): void
    {
        $this->assertNotSame('container-entrypoint-missing', DeployFailureExplainer::match(self::BUILDKIT_GIT_WARNING)['rule'] ?? null);
    }

    /** A bare-name entrypoint that is there but not executable reads the same as a missing one. */
    public function test_a_path_search_miss_also_suggests_the_execute_bit(): void
    {
        $output = 'Error response from daemon: failed to create task for container: OCI runtime create failed: '
            . 'runc create failed: unable to start container process: exec: "entrypoint.sh": executable file not found in $PATH: unknown';

        $this->assertStringContainsString('or is not executable (chmod +x)', (string) DeployFailureExplainer::explain($output));
    }

    /** @return array<string, array{0: string}> */
    public static function nonExecutableEntrypoints(): array
    {
        return [
            'runc, quoted' => ['Error response from daemon: failed to create task for container: failed to create shim task: '
                . 'OCI runtime create failed: runc create failed: unable to start container process: exec: "/entrypoint.sh": permission denied: unknown'],
            'container output' => ['app-1  | exec /entrypoint.sh: permission denied'],
            // As a current Docker prints it, verbatim but for the path.
            'runc, error during init' => ['docker: Error response from daemon: failed to create task for container: failed to create shim task: '
                . 'OCI runtime create failed: runc create failed: unable to start container process: error during container init: exec: "/entrypoint.sh": permission denied'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonExecutableEntrypoints')]
    public function test_an_absolute_entrypoint_without_the_execute_bit_is_named(string $output): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('container-entrypoint-not-executable', $match['rule'] ?? null);
        $this->assertStringContainsString('(/entrypoint.sh) is not executable', $match['message'] ?? '');
        $this->assertStringContainsString('chmod +x', $match['message'] ?? '');
    }

    /**
     * The end of `docker compose up -d` for a Dockerfile whose last stage is `FROM scratch` with no CMD or ENTRYPOINT
     * (kelseyhightower/nocode, docker/compose, dapr/dapr): the image builds, and Docker refuses to create the container.
     *
     * @return array<string, array{0: string}>
     */
    public static function imagesWithoutAStartCommand(): array
    {
        $built = "#3 exporting to image\n#3 exporting layers done\n#3 naming to docker.io/library/project-app:latest done\n"
            . "#4 resolving provenance for metadata file\n Image project-app Built\n Network project_default Creating\n"
            . " Network project_default Created\n Container project-app-1 Creating\n";

        return [
            'compose 2.3x' => [$built . " Container project-app-1 Error response from daemon: no command specified\n"
                . "Error response from daemon: no command specified\n"],
            'older compose' => [$built . " service:app:1 Error response from daemon: no command specified\n"
                . "Error response from daemon: no command specified\n"],
        ];
    }

    #[DataProvider('imagesWithoutAStartCommand')]
    public function test_an_image_without_a_start_command_is_named(string $output): void
    {
        $region = trim(FailureOutput::select($output));
        $match = ($region !== '' ? DeployFailureExplainer::match($region, $output) : null) ?? DeployFailureExplainer::match($output);

        $this->assertSame('container-command-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('sets CMD or ENTRYPOINT', $match['message'] ?? '');
        $this->assertStringContainsString('Add a CMD (or ENTRYPOINT)', $match['message'] ?? '');
        $this->assertFalse(DeployFailureExplainer::imageBuildFailed($output), 'the image was built; the start failed');
    }

    public function test_a_permission_denied_that_names_no_file_is_not_an_entrypoint(): void
    {
        $match = DeployFailureExplainer::match('exec user process caused: permission denied');

        $this->assertNotSame('container-entrypoint-not-executable', $match['rule'] ?? null);
    }

    /**
     * The same shape with a one-shot exiting non-zero rather than a bad
     * entrypoint -- Bitpoll, whose init container exits 1.
     */
    public function test_a_one_shot_exit_wins_over_the_benign_local_build_pull(): void
    {
        $output = <<<'OUT'
 bitpoll-local Pulling
 bitpoll-local Warning  failed to resolve reference "docker.io/library/bitpoll-local:latest": docker.io/library/bitpoll-local:latest: not found
#12 naming to docker.io/library/bitpoll-local:latest done
 Container bitpoll-init-1  Created
 Container bitpoll-init-1  Starting
 Container bitpoll-init-1  Error
dependency failed to start: container bitpoll-init-1 exited (1)
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('container-start-failed', $match['rule'] ?? null);
        $this->assertStringContainsString('exited with code 1', $match['message'] ?? '');
        $this->assertStringNotContainsString('base image', (string) DeployFailureExplainer::explain($output));
    }

    /**
     * The local build itself fails, so BuildKit never prints `naming to`.
     * Compose's own `Image <ref> Building` is what says the tag is built here.
     * Real `docker compose up` output (Compose v5.5.1).
     */
    public function test_a_failed_local_build_is_not_a_missing_base_image(): void
    {
        $output = <<<'OUT'
Image probe-local:latest Pulling
Image probe-local:latest Error failed to resolve reference "docker.io/library/probe-local:latest": docker.io/library/probe-local:latest: not found
Image probe-local:latest Building
#1 reading from stdin 489B done
#6 [2/2] RUN printf '<title>localbuild-app</title>\n' > /usr/share/nginx/html/index.html
#6 0.415 /bin/sh: can't create /usr/share/nginx/html/index.html: Permission denied
#6 ERROR: process "/bin/sh -c printf '<title>localbuild-app</title>\\n' > /usr/share/nginx/html/index.html" did not complete successfully: exit code: 1
failed to solve: process "/bin/sh -c printf '<title>localbuild-app</title>\\n' > /usr/share/nginx/html/index.html" did not complete successfully: exit code: 1
OUT;

        $this->assertSame('build-step-failed', DeployFailureExplainer::match($output)['rule'] ?? null);
        $this->assertStringNotContainsString('base image', (string) DeployFailureExplainer::explain($output));
    }

    /**
     * A base image that really is missing -- nothing in the log builds that tag
     * (no `naming to`) -- still reads as base-image-unavailable.
     */
    public function test_a_genuinely_missing_base_image_is_still_base_image_not_found(): void
    {
        $output = <<<'OUT'
 someapp Pulling
 someapp Warning  failed to resolve reference "ghcr.io/acme/someapp:1.4.2": ghcr.io/acme/someapp:1.4.2: not found
Error response from daemon: failed to resolve reference "ghcr.io/acme/someapp:1.4.2": not found
OUT;

        $this->assertSame('base-image-not-found', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * The benign local-build pull on its own must not claim a missing base
     * image: a lower-ranked generic failure has to surface instead.
     */
    public function test_the_benign_local_build_pull_does_not_mask_a_lower_ranked_failure(): void
    {
        $output = <<<'OUT'
 foo-local Warning  failed to resolve reference "docker.io/library/foo-local:latest": docker.io/library/foo-local:latest: not found
#9 naming to docker.io/library/foo-local:latest done
failed to solve: process "/bin/sh -c some-post-step" did not complete successfully: exit code: 1
OUT;

        $this->assertSame('build-step-failed', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** url-to-png: the host import says "access denied", the pull says "not found". */
    public function test_a_removed_image_is_named_and_reported_as_missing(): void
    {
        $output = <<<'OUT'
Host import of minio/minio:latest failed: Error response from daemon: pull access denied for minio/minio, repository does not exist or may require 'docker login'
Pulling base image minio/minio:latest
Error response from daemon: failed to resolve reference "docker.io/minio/minio:latest": docker.io/minio/minio:latest: not found
Image minio/minio Error failed to resolve reference "docker.io/minio/minio:latest": docker.io/minio/minio:latest: not found
Image minio/mc Interrupted
Error response from daemon: No such image: minio/mc:latest
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-not-found', $match['rule'] ?? null);
        $this->assertStringContainsString('The base image minio/minio:latest could not be downloaded', $match['message']);
        $this->assertStringContainsString('does not exist', $match['message']);
        $this->assertStringNotContainsString('private', $match['message']);
    }

    /** Open Food Network: a tag that was never published. */
    public function test_a_tag_that_does_not_exist_names_the_tag(): void
    {
        $output = 'failed to solve: ruby:3.4.8-alpine3.19: failed to resolve source metadata for '
            . 'docker.io/library/ruby:3.4.8-alpine3.19: docker.io/library/ruby:3.4.8-alpine3.19: not found';

        $this->assertStringStartsWith(
            'The base image ruby:3.4.8-alpine3.19 could not be downloaded: its registry says it does not exist.',
            (string) DeployFailureExplainer::explain($output)
        );
    }

    /**
     * A shared base image the engine builds and the host prune removed: the
     * host build asks for it by its plain name and docker.io does not publish
     * it. "Never published" sends the reader to rename a tag no project
     * controls, and no rebuild ran, so none is said to have failed.
     */
    public function test_a_pruned_engine_base_image_says_it_is_gone_and_how_to_build_it(): void
    {
        foreach (['panelalpha/php:8.3-apache-bookworm-pa20260924', 'panelalpha/ruby:3.3-slim-bookworm-pa0c53db49'] as $ref) {
            $output = "Unable to find image '{$ref}' locally\n"
                . "docker: Error response from daemon: manifest for {$ref} not found: manifest unknown.";

            $message = (string) DeployFailureExplainer::explain($output);

            $this->assertStringContainsString("The base image {$ref} is one this engine builds and is no longer on this server", $message);
            $this->assertStringContainsString('prewarm it', $message);
            $this->assertStringNotContainsString('pae ', $message);
            $this->assertStringNotContainsString('rebuild', $message);
            $this->assertStringNotContainsString('never published', $message);
        }
    }

    /**
     * The ad-hoc rebuild the ensure step runs: when it fails, the reason
     * the host build gave is what the reader needs, on top of the fact that
     * this is an image the engine builds rather than a missing upstream tag.
     */
    public function test_a_failed_base_image_rebuild_carries_the_build_reason(): void
    {
        $output = 'The base image panelalpha/php:8.3-apache-bookworm-pa20260924 is not on this server; '
            . "rebuilding it failed. E: Unable to locate package imagick";

        $match = DeployFailureExplainer::match($output);

        $this->assertNotNull($match);
        $this->assertSame('base-image-rebuild-failed', $match['rule']);
        $this->assertStringContainsString('rebuilding it did not work', $match['message']);
        $this->assertStringContainsString('Unable to locate package imagick', $match['message']);
    }

    public function test_docker_hubs_ambiguous_denial_says_it_is_ambiguous(): void
    {
        $output = "Error response from daemon: pull access denied for acme/private-base, repository does not exist "
            . "or may require 'docker login'";

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('acme/private-base', $message);
        $this->assertStringContainsString('both for a repository that does not exist and for a private one', $message);
    }

    public function test_an_authentication_failure_is_reported_as_private(): void
    {
        $output = 'failed to solve: ghcr.io/acme/base:1: failed to resolve source metadata for ghcr.io/acme/base:1: '
            . 'failed to authorize: failed to fetch anonymous token: unexpected status from GET request: 401 Unauthorized';

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('ghcr.io/acme/base:1', $message);
        $this->assertStringContainsString('refused access', $message);
    }

    /** CoreShop: compose pulled a private ghcr.io image anonymously. */
    public function test_a_registry_401_names_the_image_and_the_setting(): void
    {
        $output = 'time="2026-09-19T17:02:31Z" level=info msg="fetch failed" error="failed to authorize: failed to fetch '
            . 'anonymous token: unexpected status from GET request to https://ghcr.io/token?scope=repository%3Acors-gmbh'
            . '%2Fdev-compose%3Apull&service=ghcr.io: 401 Unauthorized" host=ghcr.io method=HEAD '
            . 'url="https://ghcr.io/v2/cors-gmbh/dev-compose/manifests/pimcore2026.1"' . "\n"
            . 'failed to pull OCI resource "ghcr.io/cors-gmbh/dev-compose:pimcore2026.1": failed to authorize: '
            . 'failed to fetch anonymous token: unexpected status: 401 Unauthorized';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unauthorized', $match['rule'] ?? null);
        $this->assertStringContainsString('ghcr.io/cors-gmbh/dev-compose:pimcore2026.1', $match['message']);
        $this->assertStringContainsString('registry-auth', $match['message']);
    }

    public function test_a_registrys_unauthorized_answer_is_read_from_its_manifest_url(): void
    {
        $output = 'Error response from daemon: Head "https://registry.example.com/v2/acme/app/manifests/1.2": unauthorized';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unauthorized', $match['rule'] ?? null);
        $this->assertStringContainsString('registry.example.com/acme/app:1.2', $match['message']);
    }

    /**
     * camaleon-cms: gcr.io refuses the anonymous pull token with 403, so BuildKit never requests a
     * manifest and the repository is named only in the token scope (percent-encoded, slashes and all).
     */
    public function test_a_registry_that_refuses_the_anonymous_token_names_the_repository_from_its_scope(): void
    {
        $output = '#3 ERROR: failed to authorize: *** to fetch anonymous token: *** status from GET request to '
            .'https://gcr.io/v2/token?scope=repository%3Astacksmith-images%2Fgcr.io%2Fubuntu-buildpack%3Apull'
            .'&scope=repository%3Astacksmith-images%2Fgcr.io%2Fubuntu-buildpack%3Apull&service=gcr.io: 403 Forbidden';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unauthorized', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'The image gcr.io/stacksmith-images/gcr.io/ubuntu-buildpack could not be downloaded',
            $match['message']
        );
    }

    /** lumina-finance: dhi.io, whose token endpoint answers 401 for an anonymous request. */
    public function test_a_refused_token_on_a_second_registry_names_that_registrys_repository(): void
    {
        $output = '#4 ERROR: failed to authorize: *** to fetch anonymous token: *** status from GET request to '
            .'https://dhi.io/token?scope=repository%3Anode%3Apull&service=registry.docker.io: 401 Unauthorized';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unauthorized', $match['rule'] ?? null);
        $this->assertStringContainsString('The image dhi.io/node could not be downloaded', $match['message']);
    }

    /** Docker Hub's own token endpoint: the repository, without its registry and `library` prefix. */
    public function test_a_refused_docker_hub_token_names_the_repository_the_project_uses(): void
    {
        $output = 'failed to authorize: failed to fetch anonymous token: unexpected status from GET request to '
            .'https://auth.docker.io/token?service=registry.docker.io'
            .'&scope=repository:library/node:pull: 401 Unauthorized';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unauthorized', $match['rule'] ?? null);
        $this->assertStringContainsString('The image node could not be downloaded', $match['message']);
    }

    /** A registry with basic auth, as the account's daemon reports an anonymous pull from it. */
    public function test_a_registry_asking_for_basic_auth_names_the_image(): void
    {
        $output = 'Image ' . TestNetwork::LOOPBACK . ':5000/test/whoami:1 Error failed to resolve reference "' . TestNetwork::LOOPBACK . ':5000/test/whoami:1": '
            . 'pull access denied, repository does not exist or may require authorization: authorization failed: '
            . 'no basic auth credentials';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unauthorized', $match['rule'] ?? null);
        $this->assertStringContainsString('The image ' . TestNetwork::LOOPBACK . ':5000/test/whoami:1 could not be downloaded', $match['message']);
    }

    /**
     * Monitoring problem group ece02f33f6171ebd (MiroShark, tx-ui, openclaw-office, nah.pet, hms-cpap): compose names the
     * author's own ghcr.io image, which is private or never published, and the account's daemon prints only a bare `denied`.
     */
    public function test_a_bare_registry_denied_from_compose_names_the_image_and_both_causes(): void
    {
        $output = "Could not get ghcr.io/aaronjmars/miroshark:latest into the account: Error response from daemon: "
            . "error from registry: denied denied\n"
            . "Starting application (docker compose up -d)\n"
            . "Image ghcr.io/aaronjmars/miroshark:latest Pulling\n"
            . "Image ghcr.io/aaronjmars/miroshark:latest Error error from registry: denied\n"
            . "denied\n"
            . "Error response from daemon: error from registry: denied\n"
            . "denied\n"
            . "Deploy failed: Failed to start app: Error response from daemon: error from registry: denied\ndenied";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('The base image ghcr.io/aaronjmars/miroshark:latest could not be downloaded', $match['message']);
        $this->assertStringContainsString('ghcr.io refused it', $match['message']);
        $this->assertStringContainsString('never published', $match['message']);
        $this->assertStringContainsString('build: section', $match['message']);
        $this->assertStringContainsString('registry-auth', $match['message']);
    }

    /** The image is named by a later compose line when the daemon's own first answer does not name it. */
    public function test_a_bare_registry_denied_takes_the_image_from_composes_progress_line(): void
    {
        $output = "Image ghcr.io/incognitocoder/tx-ui:latest Pulling\n"
            . "Error response from daemon: error from registry: denied\n"
            . "Image ghcr.io/incognitocoder/tx-ui:latest Error error from registry: denied\n"
            . 'denied';

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('ghcr.io/incognitocoder/tx-ui:latest', $message);
        $this->assertStringContainsString('ghcr.io refused it', $message);
    }

    public function test_a_bare_registry_denied_with_no_image_named_is_still_explained(): void
    {
        $output = "Error response from daemon: error from registry: denied\ndenied";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringContainsString('A base image this project asks for could not be downloaded', $match['message']);
    }

    public function test_docker_hubs_pull_access_denied_stays_ambiguous(): void
    {
        $output = 'Error response from daemon: pull access denied for acme/private-base, repository does not exist '
            . 'or may require \'docker login\': denied: requested access to the resource is denied';

        $this->assertSame('base-image-unavailable', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    public function test_a_401_from_something_other_than_a_registry_is_not_taken_for_one(): void
    {
        $output = "npm error code E401\nnpm error 401 Unauthorized - GET https://npm.pkg.github.com/@acme%2fui";

        $this->assertNotSame('base-image-unauthorized', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    public function test_an_unreachable_registry_says_so_and_names_the_image(): void
    {
        $output = 'failed to solve: localhost:5000/base-php:amd64: failed to do request: '
            . 'Head "https://localhost:5000/v2/base-php/manifests/amd64": '
            . 'dial tcp [::1]:5000: connect: connection refused';

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('localhost:5000/base-php:amd64', $message);
        $this->assertStringContainsString('could not be reached from this server', $message);
    }

    /**
     * IonicaBizau/github-contributions: `FROM node:5.7.1-onbuild` exists, is public and its registry answers, but the tag
     * is published only as a manifest v2 schema 1, which Docker does not pull. Not "may not exist, may be private, or
     * unreachable".
     */
    public function test_a_base_image_in_the_removed_schema_1_format_says_so(): void
    {
        $output = <<<'OUT'
Starting application (docker compose build, then up -d)
Image project-app Building
#1 reading from stdin 498B done
#2 DONE 0.2s
#3 ERROR: support Docker Image manifest version 2, schema 1 has been removed. More information at https://docs.docker.com/go/deprecated-image-specs/
------
> [internal] load metadata for docker.io/library/node:5.7.1-onbuild:
------
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile:1
--------------------
1 | >>> FROM node:5.7.1-onbuild
2 |
3 |     ENV SERVER_ADDRESS=[ip]
--------------------
failed to solve: node:5.7.1-onbuild: failed to resolve source metadata for docker.io/library/node:5.7.1-onbuild: support Docker Image manifest version 2, schema 1 has been removed. More information at https://docs.docker.com/go/deprecated-image-specs/
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertSame(
            "The base image node:5.7.1-onbuild could not be downloaded: it is published only in Docker's old image format "
                .'(manifest v2 schema 1), which Docker has removed support for, so no server can pull it. The image exists; '
                .'the project has to move to a newer tag of it, one published in the current format.',
            $match['message'] ?? null
        );
    }

    /**
     * pelican-dev/panel: BuildKit's plain progress prints the step's own
     * `#N ERROR: failed to do request` before the `failed to solve` summary.
     */
    public function test_buildkits_error_prefix_is_not_taken_for_the_image(): void
    {
        $output = '#6 ERROR: failed to do request: Head "https://localhost:5000/v2/base-php/manifests/amd64": '
            . "dial tcp [::1]:5000: connect: connection refused\n"
            . "> [internal] load metadata for localhost:5000/base-php:amd64:\n"
            . "11 | >>> FROM --platform=\$TARGETOS/\$TARGETARCH localhost:5000/base-php:\$TARGETARCH AS composer\n"
            . 'failed to solve: localhost:5000/base-php:amd64: failed to do request: '
            . 'Head "https://localhost:5000/v2/base-php/manifests/amd64": '
            . 'dial tcp [::1]:5000: connect: connection refused';

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString('The base image localhost:5000/base-php:amd64 could not be downloaded', $message);
        $this->assertStringNotContainsString('ERROR', $message);
    }

    /**
     * Automattic/wp-calypso: the registry that never answered is named only by BuildKit's manifest URL, since neither
     * the step's `#N ERROR:` nor the `failed to solve:` line puts a reference before `failed to do request`.
     */
    public function test_a_manifest_url_names_an_unreachable_base_image(): void
    {
        $request = 'failed to do request: Head "https://registry.example.com/v2/acme/cache-seed/manifests/latest": '
            . 'dial tcp ' . TestNetwork::public(41) . ':443: connect: connection refused';
        $output = "#6 ERROR: {$request}\n"
            . self::BUILDKIT_GIT_WARNING . "\n"
            . "Dockerfile:18\n--------------------\n"
            . "18 | >>> FROM \${cache_seed_image} AS cache-seed-source\n--------------------\n"
            . "failed to solve: {$request}";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-unavailable', $match['rule'] ?? null);
        $this->assertStringStartsWith(
            'The base image registry.example.com/acme/cache-seed:latest could not be downloaded: its registry could not be reached',
            $match['message'] ?? ''
        );
    }

    /** Livebook: `FROM ${BASE_IMAGE}` that only its CI fills in. */
    public function test_an_unset_build_arg_in_from_is_named(): void
    {
        $output = <<<'OUT'
#2 WARN: InvalidDefaultArgInFrom: Default value for ARG ${BASE_IMAGE} results in empty or invalid base image name (line 6)
Dockerfile:6
--------------------
   6 | >>> FROM ${BASE_IMAGE} AS base-default
--------------------
failed to solve: base name (${BASE_IMAGE}) should not be blank
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-arg-unset', $match['rule'] ?? null);
        $this->assertStringContainsString('build argument BASE_IMAGE', $match['message']);
    }

    /** neutree: `FROM --platform=linux/${ARCH}` with `ARG ARCH` that only its Makefile fills in. */
    public function test_an_unset_build_arg_in_from_platform_is_named(): void
    {
        $output = <<<'OUT'
#2 WARN: FromAsCasing: 'as' and 'FROM' keywords' casing do not match (line 4)
#2 DONE 0.1s
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile.api:58
--------------------
  56 |         -o neutree-api cmd/neutree-api/neutree-api.go
  57 |
  58 | >>> FROM --platform=linux/${ARCH} ubuntu:22.04
  59 |     ENV NODE_ENV production
--------------------
failed to solve: failed to parse platform linux/${ARCH}: "" is an invalid component of "linux/": platform specifier component must match "^[A-Za-z0-9_.-]+$": invalid argument
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-arg-unset', $match['rule'] ?? null);
        $this->assertStringContainsString('platform with the build argument ARCH (FROM --platform=.../${ARCH})', $match['message']);
        $this->assertStringContainsString('--build-arg ARCH=...', $match['message']);
    }

    public function test_an_unset_bare_build_arg_in_from_platform_is_named(): void
    {
        $match = DeployFailureExplainer::match(
            'failed to solve: failed to parse platform $TARGET_OS/amd64: "" is an invalid component of "/amd64": '
            .'platform specifier component must match "^[A-Za-z0-9_.-]+$": invalid argument'
        );

        $this->assertSame('build-arg-unset', $match['rule'] ?? null);
        $this->assertStringContainsString('build argument TARGET_OS', $match['message']);
    }

    /** aimhubio/aim: docker/Dockerfile runs `pip install aim==$AIM_VERSION`, and only its release script passes the argument. */
    public function test_a_version_pin_an_unset_build_arg_emptied_is_named(): void
    {
        $output = <<<'OUT'
#6 [3/5] RUN pip install aim==$AIM_VERSION
#6 2.185 ERROR: Could not find a version that satisfies the requirement aim== (from versions: 2.0.19, 3.29.1)
#6 2.185 ERROR: No matching distribution found for aim==
#6 ERROR: process "/bin/sh -c pip install aim==$AIM_VERSION" did not complete successfully: exit code: 1
Dockerfile:5
--------------------
   3 |     ARG AIM_VERSION
   4 |     RUN pip install Cython==3.0.10
   5 | >>> RUN pip install aim==$AIM_VERSION
--------------------
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-version-arg-unset', $match['rule'] ?? null);
        $this->assertStringContainsString('build argument AIM_VERSION (`aim==$AIM_VERSION`)', $match['message']);
        $this->assertStringContainsString('--build-arg AIM_VERSION=...', $match['message']);
        $this->assertStringContainsString('`build_args` in a panelalpha.yaml', $match['message']);
    }

    /** The braced form, quoted, with the step's own lines only in the context BuildKit printed under it. */
    public function test_a_braced_version_argument_is_found_in_the_context(): void
    {
        $output = 'ERROR: Could not find a version that satisfies the requirement my-pkg[extra]~= (from versions: 1.0)';
        $context = $output."\n".'5 | >>> RUN pip install "my-pkg[extra]~=${PKG_VERSION}"';

        $match = DeployFailureExplainer::match($output, $context);

        $this->assertSame('dependency-version-arg-unset', $match['rule'] ?? null);
        $this->assertStringContainsString('build argument PKG_VERSION', $match['message']);
    }

    /** A pin the project itself left empty has no argument to name: still a dependency that was not found. */
    public function test_an_empty_pin_without_a_build_variable_stays_dependency_not_found(): void
    {
        $output = <<<'OUT'
ERROR: Could not find a version that satisfies the requirement aim== (from versions: 3.29.1)
ERROR: No matching distribution found for aim==
OUT;

        $this->assertSame('dependency-not-found', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** saythanks.io: a version that exists, but not for the image's Python, is no build argument. */
    public function test_a_pinned_version_stays_dependency_not_found(): void
    {
        $output = <<<'OUT'
#15 9.153 ERROR: Could not find a version that satisfies the requirement mailersend==0.6.0 (from versions: 0.1.2, 0.3.5)
#15 9.153 ERROR: No matching distribution found for mailersend==0.6.0
#15 ERROR: process "/bin/sh -c python3 -m pip install -r requirements.txt" did not complete successfully: exit code: 1
OUT;

        $this->assertSame('dependency-not-found', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** DerpZhenjun/LabourLawyer: a `pip freeze` of a CUDA machine pins torch builds only PyTorch's own index has. */
    public function test_a_local_version_label_names_the_pytorch_index(): void
    {
        $output = <<<'OUT'
ERROR: Could not find a version that satisfies the requirement torch==2.5.1+cu121 (from versions: 2.2.0, 2.4.1, 2.5.0, 2.5.1, 2.6.0, 2.16.0)
[notice] A new release of pip is available: 25.0.1 -> 26.3.1
ERROR: No matching distribution found for torch==2.5.1+cu121
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-local-version', $match['rule'] ?? null);
        $this->assertStringContainsString('pins torch==2.5.1+cu121', $match['message']);
        $this->assertStringContainsString('Pin `torch==2.5.1`', $match['message']);
        $this->assertStringContainsString('--extra-index-url https://download.pytorch.org/whl/cu121', $match['message']);
    }

    /** A local label on another package names no index it cannot know. */
    public function test_a_local_version_label_on_another_package_asks_for_its_index(): void
    {
        $output = 'ERROR: Could not find a version that satisfies the requirement jaxlib==0.4.30+cuda12 (from versions: 0.4.29, 0.4.30)';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-local-version', $match['rule'] ?? null);
        $this->assertStringContainsString('`--extra-index-url <index URL>`', $match['message']);
        $this->assertStringNotContainsString('download.pytorch.org', $match['message']);
    }

    /** When PyPI lacks the version itself, dropping the label would not help: still a dependency that was not found. */
    public function test_a_local_label_on_a_missing_version_stays_dependency_not_found(): void
    {
        $output = 'ERROR: Could not find a version that satisfies the requirement torch==1.13.1+cu117 (from versions: 2.2.0, 2.5.1)';

        $this->assertSame('dependency-not-found', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** waseens/deep-search-pro: pywin32 has Windows wheels only, so pip on Linux lists no version at all. */
    public function test_a_windows_only_package_is_named(): void
    {
        $output = <<<'OUT'
ERROR: Could not find a version that satisfies the requirement pywin32==311 (from versions: none)
[notice] A new release of pip is available: 25.0.1 -> 26.3.1
ERROR: No matching distribution found for pywin32==311
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-windows-only', $match['rule'] ?? null);
        $this->assertStringContainsString('requires pywin32, which is published for Windows only', $match['message']);
        $this->assertStringContainsString('`pywin32==311; sys_platform == "win32"`', $match['message']);
    }

    /** pywin32-ctypes is pure Python and installs on Linux; chnjames/AIGEOTOOLS's langchain-aliyun is not on PyPI at all. */
    public function test_other_packages_without_versions_stay_dependency_not_found(): void
    {
        foreach (['pywin32-ctypes==0.2.3', 'langchain-aliyun<1,>=0.1.0'] as $requirement) {
            $output = "ERROR: Could not find a version that satisfies the requirement {$requirement} (from versions: none)";

            $this->assertSame('dependency-not-found', DeployFailureExplainer::match($output)['rule'] ?? null, $requirement);
        }
    }

    /** A literal platform BuildKit does not know is not a missing argument. */
    public function test_an_unknown_literal_platform_is_not_an_unset_build_arg(): void
    {
        $match = DeployFailureExplainer::match(
            'failed to solve: failed to parse platform linux/foo bar: "foo bar" is an invalid component of "linux/foo bar": '
            .'platform specifier component must match "^[A-Za-z0-9_.-]+$": invalid argument'
        );

        $this->assertNotSame('build-arg-unset', $match['rule'] ?? null);
    }

    /** Damselfly: COPY of `dotnet publish` output nothing in the Dockerfile produces. */
    public function test_a_copy_of_a_path_the_repository_lacks_is_named(): void
    {
        $output = <<<'OUT'
#7 [3/9] COPY /Models ./Models
#7 ERROR: failed to calculate checksum of ref 0o51052zxphsee0qs0ltub3k2::hsc2vutbti8fbdic83dmn289f: "/Models": not found
#10 [1/9] FROM docker.io/webreaper/damselfly-base:2.0.1@sha256:abc
#10 CANCELED
failed to solve: failed to compute cache key: failed to calculate checksum of ref 0o51052zxphsee0qs0ltub3k2::hsc2vutbti8fbdic83dmn289f: "/publish": not found
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('copies `Models`', $match['message']);
    }

    /** Picprose: `COPY --from=builder /app/package.json package-lock.json ./` resolves the bare name from the stage's root. */
    public function test_a_missing_path_copied_from_a_build_stage_names_that_stage(): void
    {
        $output = <<<'OUT'
#11 ERROR: failed to calculate checksum of ref e83czc5nai3kmu1oq9queibrb::mp53fip6qvgoc1u6pjrbhyawi: "/package-lock.json": not found
Dockerfile:23
--------------------
  21 |     ENV NEXT_TELEMETRY_DISABLED=1
  22 |
  23 | >>> COPY --from=builder /app/package.json package-lock.json ./
  24 |     COPY --from=builder /app/node_modules ./node_modules
--------------------
failed to solve: failed to compute cache key: *** to calculate checksum of ref e83czc5nai3kmu1oq9queibrb::mp53fip6qvgoc1u6pjrbhyawi: "/package-lock.json": not found
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('build stage `builder`', $match['message']);
        $this->assertStringNotContainsString('not in the repository', $match['message']);
    }

    /** The same failure with the file genuinely absent from the checkout keeps the CI wording. */
    public function test_a_missing_path_copied_from_the_checkout_is_still_a_repository_gap(): void
    {
        $output = <<<'OUT'
#8 ERROR: failed to calculate checksum of ref d4a6p8wvk3g32ie2lehmshoxm::37giz0l2n6wzcdl2yddl50nwz: "/config/docker.json": not found
Dockerfile:12
--------------------
  10 |     # This improves caching so we don't have to download the dependencies every time the code changes
  11 |     COPY package.json ./
  12 | >>> COPY config/docker.json usr/src/app/config
--------------------
failed to solve: failed to compute cache key: *** to calculate checksum of ref d4a6p8wvk3g32ie2lehmshoxm::37giz0l2n6wzcdl2yddl50nwz: "/config/docker.json": not found
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is not in the repository', $match['message']);
        $this->assertStringNotContainsString('build stage', $match['message']);
    }

    /** A stage COPY of another path in the same log says nothing about the path that is actually missing. */
    public function test_a_build_stage_copy_of_another_path_does_not_claim_the_missing_one(): void
    {
        $output = <<<'OUT'
  10 | >>> COPY --from=builder /app/package.json package-lock.json ./
#9 ERROR: failed to calculate checksum of ref d4a6p8wvk3g32ie2lehmshoxm::37giz0l2n6wzcdl2yddl50nwz: "/config/docker.json": not found
Dockerfile:12
  12 | >>> COPY config/docker.json usr/src/app/config
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is not in the repository', $match['message']);
    }

    /**
     * dpanel: the source the stage is asked for carries build arguments, so the path BuildKit printed after expanding them does
     * not appear in the instruction at all, and the stage itself has to produce it.
     */
    public function test_a_stage_copy_whose_source_carries_build_arguments_still_names_the_stage(): void
    {
        $output = <<<'OUT'
#21 ERROR: failed to calculate checksum of ref ytqo34acgnbw3n68v97vatiu4::lpjlk1z15zsw3i1irfe59vgkh: "/src/runtime/dpanel-musl-amd64": not found
Dockerfile:123
--------------------
 121 |     ENV APP_ENV=production
 122 |
 123 | >>> COPY --from=builder /src/runtime/dpanel${APP_FAMILY:+"-${APP_FAMILY}"}-musl-${TARGETARCH} /app/server/dpanel
 124 |     COPY ./config.yaml /app/server/config.yaml
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('build stage `builder`', $match['message']);
        $this->assertStringContainsString('already names it in full', $match['message']);
        $this->assertStringNotContainsString('not in the repository', $match['message']);
    }

    /** A stage COPY of a path a build argument could not have produced keeps the checkout wording. */
    public function test_a_stage_copy_reads_build_arguments_no_wider_than_the_path(): void
    {
        $output = <<<'OUT'
#7 ERROR: failed to calculate checksum of ref d4a6p8wvk3g32ie2lehmshoxm::1qy0qsezx0u2kayjnwdvmhshq: "/config/docker.json": not found
Dockerfile:12
--------------------
  11 |     COPY package.json ./
  12 | >>> COPY --from=builder ${JAR_FILE} /app/app.jar
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is not in the repository', $match['message']);
    }

    /**
     * kana-dojo: two `COPY --from=builder` steps fail at once and BuildKit marks only the later one with `>>>`, so the marker
     * sends the reader to `next.config.js` while the rule's path is the `.next/standalone` of the step that failed first. The
     * step line of the failing build id names the stage without depending on the marker.
     */
    public function test_a_step_line_names_the_stage_when_the_marker_belongs_to_another_copy(): void
    {
        $output = <<<'OUT'
#17 [runner 5/9] COPY --from=builder /app/public ./public
#17 CACHED
#18 [runner 6/9] COPY --from=builder /app/.next/standalone ./
#18 ERROR: failed to calculate checksum of ref 1mabyo7704bk9bjanoew4e59n::ul2qmkjd9vit8jsuav1hclz21: "/app/.next/standalone": not found
#19 [runner 7/9] COPY --from=builder /app/.next/static ./.next/static
#19 CACHED
#20 [runner 8/9] COPY --from=builder /app/next.config.js ./
#20 ERROR: failed to calculate checksum of ref 1mabyo7704bk9bjanoew4e59n::ul2qmkjd9vit8jsuav1hclz21: "/app/next.config.js": not found
------
> [runner 6/9] COPY --from=builder /app/.next/standalone ./:
------
> [runner 8/9] COPY --from=builder /app/next.config.js ./:
------
Dockerfile:35
--------------------
33 |     COPY --from=builder /app/.next/standalone ./
34 |     COPY --from=builder /app/.next/static ./.next/static
35 | >>> COPY --from=builder /app/next.config.js ./
36 |     COPY --from=builder /app/package.json ./
37 |
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('copies `app/.next/standalone` from its own build stage `builder`', $match['message']);
        $this->assertStringContainsString('already names it in full', $match['message']);
        $this->assertStringNotContainsString('not in the repository', $match['message']);
    }

    /** A log with no instruction block at all still names the stage, from the step line alone. */
    public function test_a_step_line_names_the_stage_without_an_instruction_block(): void
    {
        $output = <<<'OUT'
#18 [runner 6/9] COPY --from=builder /app/.next/standalone ./
#18 ERROR: failed to calculate checksum of ref 1mabyo7704bk9bjanoew4e59n::ul2qmkjd9vit8jsuav1hclz21: "/app/.next/standalone": not found
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('from its own build stage `builder`', $match['message']);
        $this->assertStringNotContainsString('not in the repository', $match['message']);
    }

    /**
     * Nexterm: `COPY --from=engine /usr/local/bin/nexterm-moonlight …`, where the `engine` stage is nothing but
     * `FROM nexterm/engine:latest` — a published image, not a stage this Dockerfile builds. Nothing in the Dockerfile can
     * produce the binary, so "that stage has to produce it" would send the reader to a line that has no such step; only
     * another tag of the image has it.
     */
    public function test_a_missing_path_copied_from_a_stage_that_is_only_an_image_names_the_image(): void
    {
        $output = <<<'OUT'
#6 [engine 1/1] FROM docker.io/nexterm/engine:latest@<digest>
#6 DONE 11.6s
#17 [stage-1 11/13] COPY --from=engine /usr/local/bin/nexterm-moonlight /usr/local/bin/nexterm-moonlight
#17 ERROR: failed to calculate checksum of ref dcbob99komww5fr65esk75o7a::x7uz8uqh16scrw7f875mnyndg: "/usr/local/bin/nexterm-moonlight": not found
#18 [stage-1 12/13] COPY --from=engine /usr/share/licenses/nexterm-moonlight/ /usr/share/licenses/nexterm-moonlight/
#18 ERROR: failed to calculate checksum of ref dcbob99komww5fr65esk75o7a::x7uz8uqh16scrw7f875mnyndg: "/usr/share/licenses/nexterm-moonlight": not found
Dockerfile:30
--------------------
28 |     COPY --from=engine /usr/share/licenses/nexterm-moonlight/ /usr/share/licenses/nexterm-moonlight/
29 |
30 | >>> COPY --from=engine /usr/share/licenses/openh264/ /usr/share/licenses/openh264/
31 |
32 |     EXPOSE 6989
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'copies `usr/local/bin/nexterm-moonlight` from the stage `engine`, which is only `FROM docker.io/nexterm/engine:latest`',
            $match['message']
        );
        $this->assertStringContainsString('the image the build pulled does not have it', $match['message']);
        $this->assertStringNotContainsString('build stage', $match['message']);
        $this->assertStringNotContainsString('not in the repository', $match['message']);
    }

    /** `COPY --from=nginx:1.27-alpine` names an image outright: a stage name cannot carry a `/` or a `:` in it. */
    public function test_a_missing_path_copied_from_an_image_reference_names_the_image(): void
    {
        $output = <<<'OUT'
#9 [4/7] COPY --from=nginx:1.27-alpine /etc/nginx/mime.types /etc/nginx/
#9 ERROR: failed to calculate checksum of ref 0o51052zxphsee0qs0ltub3k2::hsc2vutbti8fbdic83dmn289f: "/etc/nginx/mime.types": not found
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is only `FROM nginx:1.27-alpine`', $match['message']);
        $this->assertStringNotContainsString('not in the repository', $match['message']);
    }

    /** A stage the Dockerfile does build keeps the stage sentence, even when it failed to write the file. */
    public function test_a_missing_path_copied_from_a_built_stage_is_not_an_image(): void
    {
        $output = <<<'OUT'
#12 [builder 4/9] RUN cargo build --release
#12 DONE 22.4s
#18 [builder 6/9] COPY --from=builder /src/target/release/libcore.so /app/libcore.so
#18 ERROR: failed to calculate checksum of ref 1mabyo7704bk9bjanoew4e59n::ul2qmkjd9vit8jsuav1hclz21: "/src/target/release/libcore.so": not found
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('from its own build stage `builder`', $match['message']);
        $this->assertStringNotContainsString('is only `FROM', $match['message']);
    }

    /** A step line that reads the checkout says nothing about a stage, so the repository wording stays. */
    public function test_a_failing_step_that_reads_the_checkout_keeps_the_repository_wording(): void
    {
        $output = <<<'OUT'
#7 [3/9] COPY /Models ./Models
#7 ERROR: failed to calculate checksum of ref 0o51052zxphsee0qs0ltub3k2::hsc2vutbti8fbdic83dmn289f: "/Models": not found
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is not in the repository', $match['message']);
        $this->assertStringNotContainsString('build stage', $match['message']);
    }

    /** dozzle: a key the project generates and never commits is not "produced by CI" and must not be suggested as a commit. */
    public function test_a_missing_key_or_certificate_is_not_advised_into_the_repository(): void
    {
        $output = <<<'OUT'
#17 ERROR: failed to calculate checksum of ref 5pfqw1itvves2jtt79ctmjdo9::k0sv2z8978dnokg6mrxis7qfo: "/shared_key.pem": not found
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile:44
--------------------
42 |     COPY main.go ./
43 |     COPY protos ./protos
44 | >>> COPY shared_key.pem shared_cert.pem ./
45 |
46 |     # Copy assets built in the assets stage
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('key or a certificate', $match['message']);
        $this->assertStringContainsString('stay out of the repository', $match['message']);
        $this->assertStringNotContainsString('usually CI', $match['message']);
    }

    /**
     * lipi: `COPY .env.local .env.production` with `.env.local` in `.gitignore`. A developer's environment file is not produced
     * by CI, and "if the repository does have it" invites committing its secrets.
     */
    public function test_a_missing_environment_file_is_not_advised_into_the_repository(): void
    {
        $output = <<<'OUT'
#13 ERROR: failed to calculate checksum of ref u8coats6oieh60tzgrj611y0r::5g54hfnverr439j1loddkidss: "/.env.local": not found
Dockerfile:17
--------------------
15 |     COPY --from=deps /app/node_modules ./node_modules
16 |     COPY . .
17 | >>> COPY .env.local .env.production
18 |
19 |     RUN npm run build -- --no-lint
--------------------
failed to solve: failed to compute cache key: failed to calculate checksum of ref u8coats6oieh60tzgrj611y0r::5g54hfnverr439j1loddkidss: "/.env.local": not found
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('copies `.env.local`', $match['message']);
        $this->assertStringContainsString('environment file', $match['message']);
        $this->assertStringContainsString('stay out of the repository', $match['message']);
        $this->assertStringNotContainsString('usually CI', $match['message']);
        $this->assertStringNotContainsString('.dockerignore', $match['message']);
    }

    /** A template is what a repository does commit: a missing `.env.example` keeps the repository sentence. */
    public function test_a_missing_environment_template_keeps_the_repository_sentence(): void
    {
        $output = <<<'OUT'
#9 ERROR: failed to calculate checksum of ref aaaaaaaaaaaaaaaaaaaaaaaaa::bbbbbbbbbbbbbbbbbbbbbbbbb: "/config/.env.example": not found
Dockerfile:6
--------------------
5 |     WORKDIR /app
6 | >>> COPY config/.env.example ./.env
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('usually CI', $match['message']);
        $this->assertStringNotContainsString('environment file', $match['message']);
    }

    /**
     * LiveTalking: `Copy ../nerfstream /nerfstream` climbs out of the build context, which BuildKit reports as the context-root
     * path `/nerfstream`. No commit and no step before the build can put a file outside the context, so the CI wording is the
     * one advice that cannot work here.
     */
    public function test_a_copy_from_outside_the_build_context_is_not_a_ci_step(): void
    {
        $output = <<<'OUT'
#17 ERROR: failed to calculate checksum of ref ixmyuqqw19950rg7sch2xsyww::j269cb2uxhzqqb7j45n0j4tve: "/nerfstream": not found
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile:53
--------------------
51 |     # RUN pip install .
52 |
53 | >>> Copy ../nerfstream /nerfstream
54 |     WORKDIR /nerfstream
55 |     CMD ["python3", "app.py"]
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('outside the build context', $match['message']);
        $this->assertStringContainsString('`../nerfstream`', $match['message']);
        $this->assertStringNotContainsString('usually CI', $match['message']);
    }

    /** A `..` inside the context is not an escape: the source still names a path the checkout can carry. */
    public function test_a_dotdot_inside_the_context_keeps_the_repository_wording(): void
    {
        $output = <<<'OUT'
#9 ERROR: failed to calculate checksum of ref 0o51052zxphsee0qs0ltub3k2::hsc2vutbti8fbdic83dmn289f: "/dist": not found
Dockerfile:13
--------------------
11 |     RUN npm run build
12 |
13 | >>> COPY web/../dist /usr/share/nginx/html/
14 |
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is not in the repository', $match['message']);
        $this->assertStringNotContainsString('outside the build context', $match['message']);
    }

    /**
     * carbon: `COPY apps/${APP}/server` with no `--build-arg APP=…` expands to `apps//server`, and BuildKit reports the path
     * without the empty segment (`"/apps/server": not found`). Every app's `server/` is in the repository, so "a step has to
     * produce it first (usually CI)" sends the reader somewhere that cannot help: the deployment has to pass the argument.
     */
    public function test_a_copy_of_a_path_an_unset_build_argument_emptied_names_the_argument(): void
    {
        $output = <<<'OUT'
#24 [runner 7/9] COPY apps//server ./apps//server
#24 ERROR: failed to calculate checksum of ref 32jguv9i1f2kk9tw0lluld9xk::whhokyi09wem5pbgexpj85x2o: "/apps/server": not found
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile:202
--------------------
200 |     COPY packages/serve ./packages/serve
201 |     COPY packages/database/supabase/migrations ./packages/database/supabase/migrations
202 | >>> COPY apps/${APP}/server ./apps/${APP}/server
203 |     COPY --from=build /repo/apps/${APP}/build ./apps/${APP}/build
204 |     EXPOSE 3000
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('the build argument APP', $match['message']);
        $this->assertStringContainsString('`apps/${APP}/server`', $match['message']);
        $this->assertStringContainsString('build_args', $match['message']);
        $this->assertStringNotContainsString('usually CI', $match['message']);
    }

    /** The argument's name survives only in the instruction block: the step line already prints the expansion. */
    public function test_an_emptied_build_argument_is_named_from_the_instruction_block_alone(): void
    {
        $output = <<<'OUT'
#24 ERROR: failed to calculate checksum of ref 32jguv9i1f2kk9tw0lluld9xk::whhokyi09wem5pbgexpj85x2o: "/apps/server": not found
Dockerfile:202
--------------------
202 | >>> COPY apps/${APP}/server ./apps/${APP}/server
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('the build argument APP', $match['message']);
        $this->assertStringContainsString('--build-arg APP=...', $match['message']);
    }

    /**
     * streampipes: `ARG JAR_FILE=target/streampipes-core.jar` then `COPY ${JAR_FILE} application.jar`. The argument had its
     * value, so the path is a build output the project has to produce first — the checkout wording, not the argument one.
     */
    public function test_a_build_argument_that_had_its_value_keeps_the_ci_wording(): void
    {
        $output = <<<'OUT'
#11 ERROR: failed to calculate checksum of ref u9adtwdkwj5ymwa8k0u8d2q31::kxuqhlripojrz88qn0rn8prsg: "/target/streampipes-core.jar": not found
Dockerfile:18
--------------------
16 |     FROM eclipse-temurin:25-jre-alpine as builder
17 |     ARG JAR_FILE=target/streampipes-core.jar
18 | >>> COPY ${JAR_FILE} application.jar
19 |     RUN java -Djarmode=tools -jar application.jar extract --layers --launcher --destination extracted
20 |
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('usually CI', $match['message']);
        $this->assertStringNotContainsString('the build argument JAR_FILE', $match['message']);
    }

    /** `${APP:-erp}` decides its own value, so an unset argument does not explain an empty segment. */
    public function test_a_build_argument_with_a_default_keeps_the_ci_wording(): void
    {
        $output = <<<'OUT'
#7 ERROR: failed to calculate checksum of ref d4a6p8wvk3g32ie2lehmshoxm::1qy0qsezx0u2kayjnwdvmhshq: "/apps/server": not found
Dockerfile:12
--------------------
11 |     ARG APP
12 | >>> COPY apps/${APP:-erp}/server ./apps/${APP:-erp}/server
--------------------
failed to solve: failed to compute cache key
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('which is not in the repository', $match['message']);
        $this->assertStringNotContainsString('the build argument', $match['message']);
    }

    /** An ordinary build output keeps the CI wording, which is what fits it. */
    public function test_a_missing_build_output_keeps_the_ci_wording(): void
    {
        $output = <<<'OUT'
#9 ERROR: failed to calculate checksum of ref fzz6m06ju3ob1elrpspqkl5p2::7p6vqvrhxqa7ol0zb75jdb0ao: "/dist": not found
Dockerfile:13
--------------------
11 |     RUN chmod +x /docker-entrypoint.d/100-envsubst-on-app-envs.sh
12 |
13 | >>> COPY dist/ /usr/share/nginx/html/
14 |
--------------------
failed to solve: failed to compute cache key: *** to calculate checksum of ref fzz6m06ju3ob1elrpspqkl5p2::7p6vqvrhxqa7ol0zb75jdb0ao: "/dist": not found
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('usually CI', $match['message']);
        $this->assertStringContainsString('dockerignore excludes it', $match['message']);
    }

    /**
     * qpixel on Debian 11 and flexisip on CentOS 7: the
     * release's archive is gone, which the generic exit code never said.
     */
    #[DataProvider('endOfLifeArchiveProvider')]
    public function test_an_end_of_life_package_archive_is_named(string $output): void
    {
        $this->assertSame('package-archive-gone', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function endOfLifeArchiveProvider(): array
    {
        return [
            'debian 11 security pool' => [
                "#9 4.680 Err:16 http://deb.debian.org/debian-security bullseye-security/main amd64 mariadb-server-core-10.5 amd64 1:10.5.29-0+deb11u1\n"
                . "#9 4.680   404  Not Found [IP: " . TestNetwork::public(132) . " 80]\n"
                . "#9 4.867 E: Failed to fetch http://deb.debian.org/debian-security/pool/updates/main/libd/libdbi-perl/libdbi-perl_1.643-3%2bdeb11u2_amd64.deb  404  Not Found [IP: " . TestNetwork::public(132) . " 80]\n"
                . "#9 4.867 E: Unable to fetch some archives, maybe run apt-get update or try with --fix-missing?\n"
                . '#9 ERROR: process "/bin/sh -c apt-get update && apt-get install -y bison" did not complete successfully: exit code: 100',
            ],
            'centos 7 mirrorlist' => [
                "#9 0.714 Could not retrieve mirrorlist http://mirrorlist.centos.org/?release=7&arch=x86_64&repo=os&infra=container error was\n"
                . "#9 0.714 14: curl#6 - \"Could not resolve host: mirrorlist.centos.org; Unknown error\"\n"
                . "#9 0.716 Cannot find a valid baseurl for repo: base/7/x86_64\n"
                . '#9 ERROR: process "/bin/sh -c yum -y install epel-release  yum-downloadonly gdb" did not complete successfully: exit code: 1',
            ],
        ];
    }

    /**
     * Musable, and any project on a host whose address spent its anonymous GitHub quota: youtube-dl-exec's postinstall
     * asks GitHub's API for the yt-dlp release and gets GitHub's refusal back, which would otherwise read as a bare failed step.
     */
    public function test_a_postinstalls_github_download_refused_by_an_anonymous_rate_limit_is_named(): void
    {
        $address = TestNetwork::public(132);
        $output = <<<OUT
#15 22.63 npm error code 1
#15 22.63 npm error path /app/backend/node_modules/youtube-dl-exec
#15 22.63 npm error command failed
#15 22.63 npm error command sh -c node scripts/postinstall.js
#15 22.63 npm error /app/backend/node_modules/youtube-dl-exec/scripts/postinstall.js:32
#15 22.63 npm error     if (!response.ok) throw new Error(JSON.stringify(payload, null, 2))
#15 22.63 npm error Error: {
#15 22.63 npm error   "message": "API rate limit exceeded for {$address}. (But here's the good news: Authenticated requests get a higher rate limit. Check out the documentation for more details.)",
#15 22.63 npm error }
#15 ERROR: process "/bin/sh -c npm ci && npm cache clean --force" did not complete successfully: exit code: 1
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('github-rate-limited', $match['rule'] ?? null);
        $this->assertStringContainsString("GitHub's API", $match['message'] ?? '');
        $this->assertStringContainsString('GITHUB_TOKEN', $match['message'] ?? '');
        $this->assertStringNotContainsString($address, $match['message'] ?? '');
    }

    /**
     * mediamolder's runtime stage builds on debian:bookworm-slim and installs
     * Ubuntu 24.04's ffmpeg sonames, which bookworm's lists do not carry (it ships
     * libavcodec59). Both answers named only the exit code.
     */
    public function test_packages_the_base_images_release_does_not_carry_are_named(): void
    {
        $output = <<<'OUT'
#10 1.727 Reading package lists...
#10 2.288 Reading package lists...
#10 2.932 Building dependency tree...
#10 3.133 Reading state information...
#10 3.138 Package libavcodec60 is not available, but is referred to by another package.
#10 3.138 This may mean that the package is missing, has been obsoleted, or
#10 3.138 is only available from another source
#10 3.143 E: Package 'libavcodec60' has no installation candidate
#10 3.143 E: Unable to locate package libavformat60
#10 3.143 E: Unable to locate package libavdevice60
#10 ERROR: process "/bin/sh -c apt-get update && apt-get install -y --no-install-recommends libavcodec60 libavformat60" did not complete successfully: exit code: 100
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('apt-package-not-in-release', $match['rule'] ?? null);
        $this->assertStringContainsString('does not have: `libavcodec60`, `libavformat60`', $match['message']);
        $this->assertStringContainsString('belong to another distribution release', $match['message']);
    }

    /**
     * open-chat on ubuntu:24.04: every apt source timed out, so the install then
     * reported packages that are in the release as "unable to locate". Naming the
     * packages would have sent the reader to the Dockerfile instead of the network.
     */
    public function test_a_build_that_cannot_reach_the_apt_mirror_is_not_a_package_problem(): void
    {
        $stdout = "#6 32.89 Ign:1 http://archive.ubuntu.com/ubuntu noble InRelease\n"
            . "#6 39.91 Err:2 http://security.ubuntu.com/ubuntu noble-security InRelease\n"
            . '#6 39.91   Could not connect to security.ubuntu.com:80 (' . TestNetwork::public(132) . '), connection timed out\n'
            . "#6 39.91 Err:1 http://archive.ubuntu.com/ubuntu noble InRelease\n"
            . '#6 39.91   Could not connect to archive.ubuntu.com:80 (' . TestNetwork::public(132) . '), connection timed out\n'
            . "#6 39.92 Reading package lists...\n"
            . "#6 39.93 Building dependency tree...\n"
            . "#6 39.94 W: Some index files failed to download. They have been ignored, or old ones used instead.\n"
            . "#6 39.95 E: Unable to locate package curl\n"
            . "#6 39.95 E: Package 'ca-certificates' has no installation candidate\n"
            . '#6 ERROR: process "bash -c apt -yq update && apt -yqq install --no-install-recommends curl ca-certificates" did not complete successfully: exit code: 100';
        $stderr = "------\n"
            . "> [2/7] RUN ln -snf /usr/share/zoneinfo/\$TZ /etc/localtime && apt -yq update && apt -yqq install --no-install-recommends curl ca-certificates:\n"
            . "39.95 E: Unable to locate package curl\n"
            . "failed to solve: process \"bash -c apt -yq update && apt -yqq install --no-install-recommends curl ca-certificates\" did not complete successfully: exit code: 100\n";

        $raw = FailureOutput::failedBuildStep($stdout) . "\n" . $stderr;
        $region = FailureOutput::select($raw);

        $this->assertStringStartsWith('#6 39.91   Could not connect to security.ubuntu.com:80', $region);
        $this->assertSame('apt-mirror-unreachable', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * RedPlanetHQ/core on node:24.11-bullseye-slim: bullseye-security still lists openssl and answers 404 for the file, so
     * apt's own `--fix-missing` advice cannot bring it back — the release's pool was pruned. The reader needs that
     * release named, not the static "(Debian 11, CentOS 7)" list.
     */
    public function test_an_end_of_life_pool_is_named_with_the_release_its_files_belong_to(): void
    {
        $output = "#7 3.912 Get:1 http://deb.debian.org/debian bullseye/main amd64 dumb-init amd64 1.2.5-1 [13.8 kB]\n"
            . "#7 3.921 Err:2 http://deb.debian.org/debian-security bullseye-security/main amd64 openssl amd64 1.1.1w-0+deb11u8\n"
            . '#7 3.921   404  Not Found [IP: ' . TestNetwork::public(132) . " 80]\n"
            . '#7 3.934 E: Failed to fetch http://deb.debian.org/debian-security/pool/updates/main/o/openssl/openssl_1.1.1w-0%2bdeb11u8_amd64.deb  404  Not Found [IP: ' . TestNetwork::public(132) . " 80]\n"
            . "#7 3.934 E: Unable to fetch some archives, maybe run apt-get update or try with --fix-missing?\n"
            . '#7 ERROR: process "/bin/sh -c apt-get update && apt-get install -y openssl dumb-init" did not complete successfully: exit code: 100';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('package-archive-gone', $match['rule'] ?? null);
        $this->assertStringContainsString('Debian 11 (bullseye) no longer serves them', $match['message']);
        $this->assertStringContainsString('`openssl_1.1.1w-0+deb11u8_amd64.deb`', $match['message']);
        $this->assertStringContainsString('cannot bring them back', $match['message']);
        $this->assertStringNotContainsString('CentOS', $match['message']);
    }

    /** flexisip: yum's CentOS 7 mirrorlist host stopped answering, which is not a pruned Debian pool. */
    public function test_a_centos_mirrorlist_failure_keeps_its_own_sentence(): void
    {
        $output = "#9 0.714 14: curl#6 - \"Could not resolve host: mirrorlist.centos.org; Unknown error\"\n"
            . '#9 ERROR: process "/bin/sh -c yum -y install epel-release" did not complete successfully: exit code: 1';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('package-archive-gone', $match['rule'] ?? null);
        $this->assertStringContainsString('(CentOS 7)', $match['message']);
        $this->assertStringNotContainsString('Debian', $match['message']);
        $this->assertStringNotContainsString('apt-get update', $match['message']);    }

    /** Nault, codesandbox-client and arknights-mower: apt-get update finds no Release file for the base image's own release. */
    #[DataProvider('releaseMovedToArchiveProvider')]
    public function test_a_release_moved_to_the_archive_is_named(string $output, string $release, string $archive): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('package-archive-gone', $match['rule'] ?? null);
        $this->assertStringContainsString("could not read the package lists of {$release}:", $match['message']);
        $this->assertStringContainsString("point apt at {$archive}", $match['message']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function releaseMovedToArchiveProvider(): array
    {
        $ip = TestNetwork::public(132);

        return [
            'debian 10 on deb.debian.org' => [
                "#10 0.557 Err:4 http://deb.debian.org/debian buster Release\n"
                    . "#10 0.557   404  Not Found [IP: {$ip} 80]\n"
                    . "#10 0.583 E: The repository 'http://deb.debian.org/debian buster Release' does not have a Release file.\n"
                    . "#10 0.583 E: The repository 'http://deb.debian.org/debian-security buster/updates Release' does not have a Release file.\n"
                    . "#10 0.583 E: The repository 'http://deb.debian.org/debian buster-updates Release' does not have a Release file.\n"
                    . '#10 ERROR: process "/bin/sh -c apt-get update && apt-get install -y   libudev-dev" did not complete successfully: exit code: 100',
                'Debian 10 (buster)',
                'archive.debian.org',
            ],
            'debian 10 security host first' => [
                "#10 0.583 E: The repository 'http://security.debian.org/debian-security buster/updates Release' does not have a Release file.\n"
                    . "#10 0.583 E: The repository 'http://deb.debian.org/debian buster Release' does not have a Release file.\n"
                    . '#10 ERROR: process "/bin/sh -c apt update" did not complete successfully: exit code: 100',
                'Debian 10 (buster)',
                'archive.debian.org',
            ],
            'ubuntu 24.10 on a mirror' => [
                "#10 3.218 Err:8 https://mirrors.example.org/ubuntu oracular-backports Release\n"
                    . "#10 3.218   404  Not Found [IP: {$ip} 443]\n"
                    . "#10 3.288 E: The repository 'http://security.ubuntu.com/ubuntu oracular-security Release' does not have a Release file.\n"
                    . "#10 3.288 W: https://mirrors.example.org/ubuntu/dists/oracular/InRelease: No system certificates available. Try installing ca-certificates.\n"
                    . "#10 3.288 E: The repository 'https://mirrors.example.org/ubuntu oracular Release' does not have a Release file.\n"
                    . "#10 3.288 E: The repository 'https://mirrors.example.org/ubuntu oracular-updates Release' does not have a Release file.\n"
                    . '#10 ERROR: process "/bin/sh -c apt-get update && apt-get install -y python3" did not complete successfully: exit code: 100',
                'Ubuntu 24.10 (oracular)',
                'old-releases.ubuntu.com',
            ],
        ];
    }

    /** A PPA that does not publish the image's release lacks one suite of its own: the release itself is fine. */
    public function test_a_third_party_repository_without_the_release_is_not_an_end_of_life_release(): void
    {
        $output = "#9 1.204 Err:5 https://ppa.launchpadcontent.net/ondrej/php/ubuntu questing Release\n"
            . '#9 1.204   404  Not Found [IP: ' . TestNetwork::public(132) . " 443]\n"
            . "#9 1.311 E: The repository 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu questing Release' does not have a Release file.\n"
            . '#9 ERROR: process "/bin/sh -c apt-get update && apt-get install -y php8.4" did not complete successfully: exit code: 100';

        $this->assertNotSame('package-archive-gone', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** kibitzr: lxml's sdist build names the headers it lacks. */
    public function test_lxml_missing_its_headers_is_a_headers_problem(): void
    {
        $output = <<<'OUT'
#9 13.58   error: subprocess-exited-with-error
#9 13.58       Building lxml version 5.4.0.
#9 13.58       Error: Please make sure the libxml2 and libxslt development packages are installed.
#9 13.58 ERROR: Failed to build 'lxml' when getting requirements to build wheel
OUT;

        $this->assertSame('native-library-headers-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * PostersPlus and TwitchDropsMiner: pycairo's meson build finds pkg-config
     * and then reports the library it could not query, which is the same
     * missing-headers problem in meson's wording rather than pip's.
     */
    public function test_mesons_missing_dependency_is_a_headers_problem(): void
    {
        $output = <<<'OUT'
Preparing metadata (pyproject.toml): finished with status 'error'
error: subprocess-exited-with-error
× Preparing metadata (pyproject.toml) did not run successfully.
│ exit code: 1
╰─> [48 lines of output]
Found pkg-config: YES (/usr/bin/pkg-config) 1.8.1
Did not find CMake 'cmake'
Found CMake: NO
Run-time dependency cairo found: NO  (tried pkg-config)
../cairo/meson.build:31:12: ERROR: Dependency "cairo" not found (tried pkg-config)
[end of output]
OUT;

        $this->assertSame('native-library-headers-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * `dimensionalOS/dimos`, from Monitoring: PyAudio's setup.py includes PortAudio's header
     * directly, so pkg-config never speaks and the compiler's sentence is all there is.
     */
    public function test_a_source_build_missing_a_header_the_compiler_names_is_a_headers_problem(): void
    {
        $output = <<<'OUT'
running build_ext
building 'pyaudio._portaudio' extension
gcc -fno-strict-overflow -Wsign-compare -DNDEBUG -g -O3 -Wall -fPIC -I/usr/local/include -I/usr/include -c src/pyaudio/device_api.c -o build/temp.linux-x86_64-cpython-312/src/pyaudio/device_api.o
src/pyaudio/device_api.c:9:10: fatal error: portaudio.h: No such file or directory
    9 | #include "portaudio.h"
      |          ^~~~~~~~~~~~~
compilation terminated.
error: Command '['gcc', ...]' returned non-zero exit status 1.
[end of output]
OUT;

        $this->assertSame('native-library-headers-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * PowerDNS-Admin: the deploy ran on the stock `python:3.12-slim` — no
     * pkg-config there — because the project's package set did not fit the
     * image budget, and mysqlclient's setup.py reports every pkg-config probe
     * it could not run as a missing library.
     */
    public function test_a_stock_image_without_pkg_config_is_a_headers_problem(): void
    {
        $output = <<<'OUT'
Collecting mysqlclient==2.3.0 (from -r requirements.txt (line 26))
Downloading mysqlclient-2.3.0.tar.gz (102 kB)
Getting requirements to build wheel: started
Getting requirements to build wheel: finished with status 'error'
error: subprocess-exited-with-error
× Getting requirements to build wheel did not run successfully.
│ exit code: 1
╰─> [34 lines of output]
Trying pkg-config --exists mysqlclient
/bin/sh: 1: pkg-config: not found
Command 'pkg-config --exists mysqlclient' returned non-zero exit status 127.
Exception: Can not find valid pkg-config name.
[end of output]
OUT;

        $this->assertSame('native-library-headers-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * mlc-llm: scikit-build-core runs the project's own CMake, which shells out
     * to cargo for the Rust half of its native dependencies, and stops at
     * configure because no Python image carries a Rust toolchain.
     */
    public function test_a_native_build_that_needs_cargo_is_named(): void
    {
        $output = <<<'OUT'
*** scikit-build-core 1.1.2 using CMake 4.4.5 (wheel)
*** Configuring CMake...
-- Build with contrib.random
-- VERSION: 0.2.2
CMake Error at CMakeLists.txt:188 (message):
  Cargo is not found! Please install cargo.
-- Configuring incomplete, errors occurred!
*** CMake configuration failed
[end of output]
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-needs-cargo', $match['rule'] ?? null);
        $this->assertStringContainsString('`cargo`', (string) ($match['message'] ?? ''));
    }

    /**
     * omnigent: the project's own setup.py builds a pnpm web UI while pip installs it, and
     * aborts because the image has no Node — it wants 22.13, which no distribution package
     * provides either. The log names the dependency and says how to skip the step.
     */
    public function test_a_project_build_that_needs_node_is_named(): void
    {
        $output = <<<'OUT'
running build_py
omnigent build: Node.js not found on PATH, so the web UI cannot be built. Node.js 22.13.0 or newer is required. Install it from https://nodejs.org/en/download and retry, or run with OMNIGENT_SKIP_WEB_UI=true to skip the web UI build.
error: Failed to build `omnigent @ file:///app`
[end of output]
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-needs-node', $match['rule'] ?? null);
        $this->assertStringContainsString('22.13.0 or newer', (string) ($match['message'] ?? ''));
    }

    /** hatch-jupyter-builder's jlpm, which is the same cause in a dependency's build. */
    public function test_jlpms_node_complaint_is_the_same_cause(): void
    {
        $output = <<<'OUT'
INFO:hatch_jupyter_builder.utils:Running jupyter-builder
  File ".../jupyter_builder/jlpm.py", line 42, in _which_node_js
    raise ValueError(msg)
ValueError: Please install Node.js and npm before continuing installation. You may be able to install Node.js from your package manager, from conda, or directly from the Node.js website.
error: metadata-generation-failed
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('native-build-needs-node', $match['rule'] ?? null);
        $this->assertStringContainsString('Node.js', (string) ($match['message'] ?? ''));
    }

    /** Ghostfolio: BuildKit's own wording for a step its cgroup starved. */
    public function test_buildkits_resource_exhausted_is_out_of_memory(): void
    {
        $output = 'failed to solve: ResourceExhausted: process "/bin/sh -c npm run build:production" '
            . 'did not complete successfully: cannot allocate memory';

        $this->assertSame('out-of-memory', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** Floci UI: npm's arborist crashed, which npm reports as an error about nothing the project declared. */
    public function test_npms_own_tree_crash_is_not_read_as_a_dependency_problem(): void
    {
        $output = <<<'OUT'
#14 [frontend-build 4/6] RUN npm install
#14 22.78 npm error Cannot read properties of null (reading 'edgesOut')
#14 22.79 npm notice
#14 22.79 npm error A complete log of this run can be found in: /root/.npm/_logs/2026-11-21T13_31_28_371Z-debug-0.log
#14 ERROR: process "/bin/sh -c npm install" did not complete successfully: exit code: 1
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('npm-dependency-tree-crash', $match['rule'] ?? null);
        $this->assertStringContainsString('a bug inside npm', $match['message'] ?? '');
    }

    /** stone-yu/ai-draw: its Dockerfile runs `npm install -g pnpm`, so the current pnpm (12) refuses sqlite3's build script. */
    public function test_explains_pnpm_refusing_build_scripts_the_project_never_approved(): void
    {
        $output = <<<'OUT'
#10 [builder 5/8] RUN pnpm install --prod --registry=https://registry.npmmirror.com/
#10 17.57 Error: ERR_PNPM_IGNORED_BUILDS
#10 17.57
#10 17.57   × installing dependencies
#10 17.57   ╰─▶ Ignored build scripts: sqlite3@5.1.7
#10 17.57   help: Run "pnpm approve-builds" to pick which dependencies should be allowed to run scripts.
#10 17.57
#10 ERROR: process "/bin/sh -c pnpm install --prod --registry=https://registry.npmmirror.com/" did not complete successfully: exit code: 1
OUT;

        $this->assertSame([
            'rule' => 'pnpm-build-scripts-not-approved',
            'message' => 'pnpm stopped the install because dependencies want to run build scripts (sqlite3) that the project '
                .'has not approved (ERR_PNPM_IGNORED_BUILDS). pnpm 11 and newer fail the install on this, where pnpm 10 only '
                .'warned, and they read the approval only from pnpm-workspace.yaml, not from package.json\'s `pnpm` field. '
                .'A Dockerfile that installs pnpm without a version (`npm install -g pnpm`, `corepack enable pnpm` with no '
                .'`packageManager` in package.json) now gets such a pnpm. Pin the pnpm the project was made with '
                .'(`packageManager` in package.json, or `pnpm@10` in the Dockerfile), or approve the builds in '
                .'pnpm-workspace.yaml (`allowBuilds: { sqlite3: true }`) and copy that file into the image before the install.',
        ], DeployFailureExplainer::match($output));
    }

    /** Versions and repeats drop out of the list, a scope's `@` stays, and a long list is cut at four names. */
    public function test_pnpm_build_scripts_list_names_each_package_once(): void
    {
        $output = "#13 10.70 Error: ERR_PNPM_IGNORED_BUILDS\n"
            ."#13 10.70   ╰─▶ Ignored build scripts: esbuild@0.18.20, esbuild@0.19.12, @swc/core@1.3.0, sharp@0.34.5, "
            ."better-sqlite3@12.8.0, unrs-resolver@1.11.1\n";

        $message = (string) DeployFailureExplainer::explain($output);

        $this->assertStringContainsString(
            'build scripts (esbuild, @swc/core, sharp, better-sqlite3 and 1 more) that the project has not approved',
            $message
        );
        $this->assertStringContainsString('`allowBuilds: { esbuild: true, @swc/core: true, sharp: true, better-sqlite3: true }`', $message);
    }

    /** pnpm 10/11 print code and list on one line, with a full stop after the list. */
    public function test_pnpm_build_scripts_in_the_one_line_form(): void
    {
        $output = ' ERR_PNPM_IGNORED_BUILDS  Ignored build scripts: esbuild@0.27.4.';

        $this->assertSame('pnpm-build-scripts-not-approved', DeployFailureExplainer::match($output)['rule'] ?? null);
        $this->assertStringContainsString('build scripts (esbuild) that', (string) DeployFailureExplainer::explain($output));
    }

    /** pnpm 10's warning carries the same list but the install goes on: the failure is elsewhere. */
    public function test_pnpm_ignored_build_scripts_warning_alone_is_not_the_cause(): void
    {
        $output = "#9 4.1 ╭ Warning ─────────────────────────────────────────╮\n"
            ."#9 4.1 │   Ignored build scripts: esbuild.                 │\n"
            ."#9 4.1 │   Run \"pnpm approve-builds\" to pick which dependencies should be allowed to run scripts. │\n"
            ."#9 9.2 error: Cannot find module 'vite'\n";

        $this->assertNotSame('pnpm-build-scripts-not-approved', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** koel: vite-plus bumped to 1.5.1, its vite alias left at vite-plus-core 1.3.0. */
    public function test_a_vite_plus_core_behind_vite_plus_names_both_versions_and_the_alias(): void
    {
        $output = <<<'OUT'
Compiling frontend assets on host
Host build network: panelalpha-build (internet only)
Preparing pnpm@10.32.1 for immediate activation...
node_modules cache hit
node_modules installed, building
> koel@ build /app
> vp build && pnpm run build:sw
error: Failed to resolve vite command: GenericFailure, Expected @voidzero-dev/vite-plus-core@1.5.1, but found @voidzero-dev/vite-plus-core@1.3.0 at /app/node_modules/.pnpm/@voidzero-dev+vite-plus-core@1.3.0_@types+node@24.0.7_@volar+typescript@2.4.28_@vue+lan_6a649344e36bcd7df0445ca374f326df/node_modules/@voidzero-dev/vite-plus-core/package.json. Run `vp migrate` to align the Vite alias, then run `vp install`.
 ELIFECYCLE  Command failed with exit code 1.
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('vite-plus-core-mismatch', $match['rule'] ?? null);
        $this->assertStringContainsString('needs @voidzero-dev/vite-plus-core 1.5.1', $match['message'] ?? '');
        $this->assertStringContainsString('aliases vite to @voidzero-dev/vite-plus-core 1.3.0', $match['message'] ?? '');
        $this->assertStringContainsString('`vite: npm:@voidzero-dev/vite-plus-core@1.5.1`', $match['message'] ?? '');
    }

    /** minthcm: the account daemon's libnetwork socket was missing. */
    public function test_a_missing_libnetwork_socket_is_a_server_fault(): void
    {
        $output = <<<'OUT'
#11 [ 6/12] RUN ln -s /etc/php/8.2/mods-available/php-minthcm.ini /etc/php/8.2/cli/conf.d/20-minthcm.ini
#11 0.190 runc run failed: unable to start container process: error during container init: error running prestart hook #0: exit status 1, stdout: , stderr: dial unix /var/run/docker/libnetwork/fbd506163a34.sock: connect: no such file or directory
failed to receive status: rpc error: code = Unavailable desc = error reading from server: EOF
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-daemon-fault', $match['rule'] ?? null);
        $this->assertStringContainsString('not in the project', $match['message']);
    }

    /**
     * A multi-stage Dockerfile build on a 4 GB host whose status stream
     * closed mid-step with a transport EOF. No runc line and no failed step above it: the daemon itself went away.
     */
    public function test_a_build_status_stream_that_ends_without_a_failed_step_is_the_daemons(): void
    {
        $output = <<<'OUT'
#21 [admin-area 6/6] RUN npm ci --no-audit --no-fund     && npm run build
#21 275.1 > vue-material-admin-full@0.1.0 build
#21 278.1 -  Building for production...
#21 286.0 Browserslist: caniuse-lite is outdated. Please run:
#21 286.0   npx update-browserslist-db@latest
#21 286.0   Why you do it regularly: https://github.com/browserslist/update-db#readme
failed to receive status: rpc error: code = Unavailable desc = error reading from server: EOF
OUT;

        $match = DeployFailureExplainer::match(FailureOutput::select($output) ?: $output);

        $this->assertSame('build-daemon-lost', $match['rule'] ?? null);
        $this->assertStringContainsString('Docker daemon stopped answering', $match['message'] ?? '');
        $this->assertStringContainsString('Deploy again', $match['message'] ?? '');
    }

    /** The same stream, as the Docker CLI itself prints it when the daemon is restarted under a plain build. */
    public function test_the_docker_clis_own_wording_of_a_lost_daemon_is_named(): void
    {
        $output = "#6 [2/3] RUN echo building > /tmp/marker && sleep 900\n"
            .'ERROR: failed to build: failed to receive status: rpc error: code = Unavailable desc = '
            ."error reading from server: EOF\n";

        $this->assertSame('build-daemon-lost', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * Project deadair, reproduced on a sysbox dind with the containerd image store: `--mount=from` a stage image of more than one
     * layer is refused by the account's Docker. `COPY --from` the same stage builds.
     */
    public function test_a_multi_layer_stage_that_could_not_be_mounted_names_the_copy_way_out(): void
    {
        $output = <<<'OUT'
#6 [app 2/2] RUN --mount=from=tts,target=/mnt/tts set -eux; cat /mnt/tts/data/hello
#6 0.173 runc run failed: unable to start container process: error during container init: error mounting "overlay" to rootfs at "/mnt/tts": mount src=overlay, dst=/mnt/tts, dstFd=/proc/thread-self/fd/11, data=lowerdir=/var/lib/docker/containerd/daemon/io.containerd.snapshotter.v1.overlayfs/snapshots/5/fs:/var/lib/docker/containerd/daemon/io.containerd.snapshotter.v1.overlayfs/snapshots/4/fs,userxattr,index=off: invalid argument
#6 ERROR: process "/bin/sh -c set -eux; cat /mnt/tts/data/hello" did not complete successfully: exit code: 1
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('stage-mount-refused', $match['rule'] ?? null);
        $this->assertStringContainsString('(/mnt/tts)', $match['message']);
        $this->assertStringContainsString('COPY --from=<stage>', $match['message']);
        $this->assertStringContainsString('not of the project', $match['message']);
    }

    /** The monitoring copy of the same failure: the account's paths are redacted to a base64 marker and the reason is cut off. */
    public function test_a_redacted_stage_mount_refusal_is_still_named(): void
    {
        $output = <<<'OUT'
#42 [stage-7 10/45] RUN --mount=from=tts,target=/mnt/tts set -eux;
#42 0.419 runc run failed: unable to start container process: error during container init: error mounting "overlay" to rootfs at "/mnt/tts": mount src=overlay, dst=/mnt/tts, data=lowerdir=/PF9dQy5jb21lL2RlYWRhaXIvZG9ja2VyL2NvbnRhaW5lcmQvZGF...containerd.snapshotter.v1.overlayfs/snapshots/113/fs:...
#42 ERROR: process "/bin/sh -c set -eux;" did not complete
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('stage-mount-refused', $match['rule'] ?? null);
    }

    /** Project Maya: `ARG LLAMA_CPP_COMMIT` has no default and only `docker/build.sh` passes it, so `test -n` stopped the step. */
    public function test_a_build_arg_only_the_projects_own_build_script_passes_is_named(): void
    {
        $output = <<<'OUT'
#13 [build 4/7] RUN test -n "$LLAMA_CPP_COMMIT"     && curl -fsSL -o /tmp/llama.zip "https://github.com/ggml-org/llama.cpp/archive/${LLAMA_CPP_COMMIT}.zip"     && unzip -q /tmp/llama.zip -d /tmp     && mv "/tmp/llama.cpp-${LLAMA_CPP_COMMIT}" /llama.cpp     && rm /tmp/llama.zip
#13 ERROR: process "/bin/sh -c test -n \"$LLAMA_CPP_COMMIT\"     && curl -fsSL -o /tmp/llama.zip \"https://github.com/ggml-org/llama.cpp/archive/${LLAMA_CPP_COMMIT}.zip\"     && unzip -q /tmp/llama.zip -d /tmp     && mv \"/tmp/llama.cpp-${LLAMA_CPP_COMMIT}\" /llama.cpp     && rm /tmp/llama.zip" did not complete successfully: exit code: 1
Dockerfile:34
--------------------
  34 | >>> RUN test -n "$LLAMA_CPP_COMMIT" \
--------------------
failed to solve: process "/bin/sh -c test -n \"$LLAMA_CPP_COMMIT\"     && curl -fsSL -o /tmp/llama.zip \"https://github.com/ggml-org/llama.cpp/archive/${LLAMA_CPP_COMMIT}.zip\"" did not complete successfully: exit code: 1
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-arg-guard-unset', $match['rule'] ?? null);
        $this->assertStringContainsString('build argument LLAMA_CPP_COMMIT', $match['message'] ?? '');
    }

    /** The guard rule sits after the specific ones, so a build step it heads that failed for its own reason keeps that reason. */
    public function test_a_guarded_build_step_that_failed_for_its_own_reason_keeps_that_reason(): void
    {
        $output = <<<'OUT'
#5 0.4 test -n "$RELEASE"
#5 9.1 error: could not compile `serde` (lib) due to 2 previous errors
#5 ERROR: process "/bin/sh -c test -n \"$RELEASE\" && cargo build --release" did not complete successfully: exit code: 101
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertNotSame('build-arg-guard-unset', $match['rule'] ?? null);
    }

    /**
     * Automad's `npm ci`, verbatim apart from the log path. The
     * ERESOLVE lines are warnings npm resolved; the failure is the lockfile.
     */
    public function test_an_out_of_sync_lockfile_is_not_a_dependency_conflict(): void
    {
        $output = <<<'OUT'
npm warn ERESOLVE overriding peer dependency
npm warn While resolving: @scaleflex/icons@1.0.0-beta.99
npm warn Found: react@18.2.0
npm warn Could not resolve dependency:
npm warn peer react@"^16.13.1" from @scaleflex/icons@1.0.0-beta.99
npm warn Conflicting peer dependency: react@16.14.0
npm error code EUSAGE
npm error
npm error `npm ci` can only install packages when your package.json and package-lock.json or npm-shrinkwrap.json are in sync. Please update your lock file with `npm install` before continuing.
npm error
npm error Missing: yaml@2.9.1 from lock file
npm error
npm error Clean install a project
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('npm-lockfile-out-of-sync', $match['rule'] ?? null);
        $this->assertStringContainsString('Missing: yaml@2.9.1 from lock file', $match['message'] ?? '');
    }

    public function test_resolved_peer_warnings_alone_are_not_a_dependency_conflict(): void
    {
        $output = <<<'OUT'
#11 12.30 npm warn ERESOLVE overriding peer dependency
#11 12.31 npm WARN Conflicting peer dependency: react@16.14.0
OUT;

        $this->assertNull(DeployFailureExplainer::match($output));
    }

    public function test_an_npm_eresolve_error_is_still_a_dependency_conflict(): void
    {
        $output = "#11 9.1 npm error code ERESOLVE\n#11 9.1 npm error ERESOLVE unable to resolve dependency tree\n";

        $this->assertSame('dependency-conflict', DeployFailureExplainer::match($output)['rule'] ?? null);
        $this->assertSame(
            "The project's dependencies conflict with each other and could not be installed. Align those versions "
                .'in package.json, or install with `--legacy-peer-deps` (in the Dockerfile that installs them), and '
                .'commit the result: npm will not resolve them on its own.',
            DeployFailureExplainer::match($output)['message'] ?? null
        );
    }

    /**
     * A repository Dockerfile's `npm install` (LayerNorm/overlay-web, Monitoring group af226cd6af7296eb): the sentence names the
     * pair npm reported, also when only {@see FailureOutput::select()}'s window reaches the explainer.
     */
    public function test_a_dependency_conflict_names_the_pair_npm_reported(): void
    {
        $output = <<<'OUT'
#12 [build 5/7] RUN npm install
#12 5.453 npm error code ERESOLVE
#12 5.453 npm error ERESOLVE could not resolve
#12 5.453 npm error
#12 5.453 npm error While resolving: @tiptap/extension-superscript@3.22.5
#12 5.453 npm error Found: @tiptap/core@3.31.3
#12 5.453 npm error node_modules/@tiptap/core
#12 5.453 npm error   peer @tiptap/core@"3.31.3" from @tiptap/extension-blockquote@3.31.3
#12 5.453 npm error   node_modules/@tiptap/extension-blockquote
#12 5.453 npm error     @tiptap/extension-blockquote@"3.31.3" from @tiptap/starter-kit@3.31.3
#12 5.453 npm error     node_modules/@tiptap/starter-kit
#12 5.453 npm error       @tiptap/starter-kit@"3.31.3" from the root project
#12 5.453 npm error
#12 5.453 npm error Could not resolve dependency:
#12 5.453 npm error peer @tiptap/core@"3.22.5" from @tiptap/extension-superscript@3.22.5
#12 5.453 npm error node_modules/@tiptap/extension-superscript
#12 5.453 npm error   @tiptap/extension-superscript@"^3.22.5" from the root project
#12 5.453 npm error
#12 5.453 npm error Fix the upstream dependency conflict, or retry
#12 5.453 npm error this command with --force or --legacy-peer-deps
#12 ERROR: process "/bin/sh -c npm install" did not complete successfully: exit code: 1
OUT;

        $expected = "The project's dependencies conflict with each other and could not be installed: npm was "
            .'resolving @tiptap/extension-superscript@3.22.5 and found @tiptap/core@3.31.3 in the tree, which breaks '
            .'a peer range another dependency declares. Align those versions in package.json, or install with '
            .'`--legacy-peer-deps` (in the Dockerfile that installs them), and commit the result: npm will not '
            .'resolve them on its own.';

        foreach ([$output, FailureOutput::select($output)] as $given) {
            $this->assertSame(['rule' => 'dependency-conflict', 'message' => $expected], DeployFailureExplainer::match($given));
        }
    }

    /** Vite's `--debug` config dump prints `createResolver` (Sunshine). */
    public function test_a_word_containing_eresolve_is_not_a_dependency_conflict(): void
    {
        $output = "  createResolver: [Function: createResolver],\nStatic build finished but dist/index.html is missing\n";

        $this->assertNull(DeployFailureExplainer::match($output));
    }

    /**
     * The account container's start, under compose's progress, with sysbox-fs not running and its socket gone.
     */
    public function test_a_missing_sysbox_fs_socket_is_the_runtime_not_the_project(): void
    {
        $output = <<<'OUT'
 Container shop  Recreate
 Container shop  Recreated
 Container shop  Starting
Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime create failed: failed to get config from sysbox-fs: failed to get sysbox-fs mountpoint: rpc error: code = Unavailable desc = connection error: desc = "transport: Error while dialing: dial unix /run/sysbox/sysfs.sock: connect: no such file or directory"
OUT;

        foreach ([$output, FailureOutput::select($output)] as $given) {
            $this->assertSame([
                'rule' => 'sysbox-not-running',
                'message' => 'The sysbox runtime is not running on the engine host (sysbox-fs does not answer), so no '
                    .'project container can start or build. This is a problem on the server, not in the project: '
                    .'restart sysbox on the host (`systemctl restart sysbox`), then deploy again.',
            ], DeployFailureExplainer::match($given));
        }
        $this->assertStringStartsWith('Error response from daemon:', FailureOutput::select($output));
    }

    public function test_the_socket_alone_still_names_sysbox_fs(): void
    {
        $match = DeployFailureExplainer::match('desc = "transport: Error while dialing: dial unix /run/sysbox/sysfs.sock: connect: no such file or directory"');

        $this->assertSame('sysbox-not-running', $match['rule'] ?? null);
    }

    /** What a deploy refused by the sysbox preflight failed with. */
    public function test_a_refused_preflight_names_the_daemons_that_are_down(): void
    {
        $match = DeployFailureExplainer::match('sysbox is not running on the engine host (sysbox-fs failed, sysbox-mgr inactive)');

        $this->assertSame('sysbox-not-running', $match['rule'] ?? null);
        $this->assertStringStartsWith(
            'The sysbox runtime is not running on the engine host (sysbox-fs failed, sysbox-mgr inactive), so no project container',
            $match['message'] ?? ''
        );
    }

    /**
     * A sysbox-fs that crashed or restarted answers every mount ENOSYS, and outranks the generic build-step rule.
     */
    #[DataProvider('lostSysboxFsProvider')]
    public function test_a_mount_answered_function_not_implemented_is_a_lost_sysbox_fs(string $output, string $leads): void
    {
        $region = FailureOutput::select($output);

        $this->assertStringStartsWith($leads, $region);
        foreach ([$region, $output] as $given) {
            $match = DeployFailureExplainer::match($given);
            $this->assertSame('sysbox-fs-connection-lost', $match['rule'] ?? null);
            $this->assertStringContainsString('`systemctl restart sysbox`', $match['message'] ?? '');
            $this->assertStringContainsString('recreate the project\'s container', $match['message'] ?? '');
        }
    }

    /** @return array<string, array{string, string}> */
    public static function lostSysboxFsProvider(): array
    {
        return [
            'runc mounting /proc' => [<<<'OUT'
#16 [ 5/9] RUN npm ci --no-audit --no-fund
#16 0.300 runc run failed: unable to start container process: error during container init: error mounting "proc" to rootfs at "/proc": mount src=proc, dst=/proc, dstFd=/proc/thread-self/fd/15, flags=MS_NOSUID|MS_NODEV|MS_NOEXEC: function not implemented
#16 ERROR: process "/bin/sh -c npm ci --no-audit --no-fund" did not complete successfully: exit code: 1
WARNING: current commit information was not captured by the build: failed to read current commit information with git rev-parse --is-inside-work-tree
failed to solve: process "/bin/sh -c npm ci --no-audit --no-fund" did not complete successfully: exit code: 1
OUT, '#16 0.300 runc run failed:'],
            'runc masking /proc/asound' => [<<<'OUT'
#13 [build 6/7] RUN pnpm turbo run build --filter=@shop/web  && chown -R node:node apps/web/.next
#13 1.274 runc run failed: unable to start container process: error during container init: can't mask dir "/proc/asound": mount src=tmpfs, dst=/proc/asound, flags=MS_RDONLY, data=nr_blocks=1,nr_inodes=2: function not implemented
#13 ERROR: process "/bin/sh -c pnpm turbo run build --filter=@shop/web  && chown -R node:node apps/web/.next" did not complete successfully: exit code: 1
WARNING: current commit information was not captured by the build: failed to read current commit information with git rev-parse --is-inside-work-tree
Dockerfile:21
--------------------
OUT, '#13 1.274 runc run failed:'],
            'BuildKit mounting the Dockerfile' => [<<<'OUT'
 Image project-app Building
#1 [internal] load build definition from Dockerfile
failed to solve: failed to read dockerfile: failed to mount /home/shop/docker/tmp/buildkit-mount3004835556: [{Type:bind Source:/home/shop/docker/containerd/daemon/io.containerd.snapshotter.v1.overlayfs/snapshots/242/fs Target: Options:[rbind ro]}]: mount source: "/home/shop/docker/containerd/daemon/io.containerd.snapshotter.v1.overlayfs/snapshots/242/fs", target: "/home/shop/docker/tmp/buildkit-mount3004835556", fstype: bind, flags: 20481, data: "", err: function not implemented
OUT, 'failed to solve: failed to read dockerfile: failed to mount'],
        ];
    }

    /**
     * sysbox-fs refused the FUSE mount it makes for a container, which is what an Ubuntu 25.10+ fusermount3
     * AppArmor profile does to /var/lib/sysboxfs; the account container then only reports the initialization error.
     */
    public function test_a_refused_sysbox_fs_fuse_mount_is_the_host_apparmor_profile(): void
    {
        $output = <<<'OUT'
 Container shop  Creating 
 Container shop  Created 
 Container shop  Starting 
 Container shop  Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime create failed: failed to pre-register with sysbox-fs: failed to pre-register container with sysbox-fs: rpc error: code = Internal desc = Initialization error for container-id 14eae9cf03e8d5b2cf82edaf803bceeea568f7768b883f2b6a752e4925fdecaf 
Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime create failed: failed to pre-register with sysbox-fs: failed to pre-register container with sysbox-fs: rpc error: code = Internal desc = Initialization error for container-id 14eae9cf03e8d5b2cf82edaf803bceeea568f7768b883f2b6a752e4925fdecaf
OUT;

        foreach ([$output, FailureOutput::select($output)] as $given) {
            $match = DeployFailureExplainer::match($given);

            $this->assertSame('sysbox-fuse-mount-refused', $match['rule'] ?? null);
            $this->assertStringContainsString('fusermount3 AppArmor profile', $match['message'] ?? '');
            $this->assertStringContainsString('install-sysbox.sh', $match['message'] ?? '');
            $this->assertStringContainsString('This is a problem on the server, not in the project', $match['message'] ?? '');
        }
    }

    /** A container id in some other sentence is not sysbox-fs's initialization error. */
    public function test_a_container_id_without_a_sysbox_fs_initialization_error_is_not_this_rule(): void
    {
        $this->assertNotSame(
            'sysbox-fuse-mount-refused',
            DeployFailureExplainer::match('Error: cannot find container-id a1b2c3 in the compose project')['rule'] ?? null
        );
    }

    /** Node's own ENOSYS is the application's, not a mount the runtime refused. */
    public function test_an_applications_function_not_implemented_is_not_a_lost_sysbox_fs(): void
    {
        $output = <<<'OUT'
#12 4.511 Error: ENOSYS: function not implemented, copyfile '/app/node_modules/.cache/a' -> '/app/dist/a'
#12 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1
OUT;

        $this->assertNotSame('sysbox-fs-connection-lost', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * BuildKit refuses an empty, comment-only or ARG-only Dockerfile before any pull, and nothing else says why.
     */
    public function test_a_dockerfile_with_no_from_line_is_explained(): void
    {
        $match = DeployFailureExplainer::match('failed to solve: no build stage in current context');

        $this->assertSame('dockerfile-no-from', $match['rule'] ?? null);
        $this->assertSame(
            'The Dockerfile has no FROM line, so there is nothing to build. '
                .'Start it with `FROM <base image>`, or remove it so the engine detects the project itself.',
            $match['message'] ?? null
        );
    }

    /**
     * A build step that downloads its own runtime runs it with the image's loader: Node from nodejs.org links libatomic, which
     * the Maven image is not guaranteed to carry, and the child dies before its first line. Maven prints that behind `[INFO]`
     * (a plugin relaying stderr) or `[ERROR]` (npm's own task), and both name the library — not the plugin goal that relays it.
     */
    #[DataProvider('missingSharedLibraryProvider')]
    public function test_a_binary_the_build_downloaded_that_cannot_load_a_library_names_it(string $output, string $program): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-image-missing-library', $match['rule'] ?? null);
        $this->assertStringContainsString('`'.$program.'`', $match['message'] ?? '');
        $this->assertStringContainsString('libatomic.so.1', $match['message'] ?? '');
    }

    /** @return array<string, array{string, string}> */
    public static function missingSharedLibraryProvider(): array
    {
        return [
            // github.com/wushuo894/ani-rss: the pnpm goal relays the loader's own sentence.
            'pnpm task, Maven prints it as INFO' => [
                "[INFO] --- frontend:2.0.1:pnpm (install) @ ani-rss-ui ---\n"
                ."[INFO] Running 'pnpm install --frozen-lockfile' in /app/ani-rss-ui\n"
                ."[INFO] /app/ani-rss-ui/node/node: error while loading shared libraries: libatomic.so.1:"
                ." cannot open shared object file: No such file or directory\n"
                ."[INFO] BUILD FAILURE\n"
                ."[ERROR] Failed to execute goal com.github.eirslett:frontend-maven-plugin:2.0.1:pnpm (install)"
                ." on project ani-rss-ui: Failed to run task: 'pnpm install --frozen-lockfile' failed."
                .' org.apache.commons.exec.ExecuteException: Process exited with an error: 127 (Exit value: 127)',
                '/app/ani-rss-ui/node/node',
            ],
            // github.com/codecentric/spring-boot-admin: the same loader sentence, this time on stderr as Maven prints it.
            'npm task, Maven prints it as ERROR' => [
                "[ERROR] /app/spring-boot-admin-server-ui/node/node: error while loading shared libraries: libatomic.so.1:"
                ." cannot open shared object file: No such file or directory\n"
                ."[ERROR] Failed to execute goal com.github.eirslett:frontend-maven-plugin:2.0.2:npm (npm-install)"
                ." on project spring-boot-admin-server-ui: Failed to run task: 'npm ci' failed.",
                '/app/spring-boot-admin-server-ui/node/node',
            ],
        ];
    }

    /**
     * ...and when no line names the binary, the rule still names the library rather than the goal above it.
     */
    public function test_a_loader_error_without_a_program_path_still_names_the_library(): void
    {
        $match = DeployFailureExplainer::match(
            "node: error while loading shared libraries: libatomic.so.1: cannot open shared object file: No such file or directory\n"
        );

        $this->assertSame('build-image-missing-library', $match['rule'] ?? null);
        $this->assertStringContainsString('`node` that needs the shared library libatomic.so.1', $match['message'] ?? '');
    }

    public function test_the_unreadable_dockerfile_form_is_explained_too(): void
    {
        $output = 'failed to solve: failed to read dockerfile: no build stage in current context';

        $this->assertSame('dockerfile-no-from', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    #[DataProvider('stageLessDockerfileProvider')]
    public function test_each_way_buildkit_names_a_dockerfile_with_no_from_is_explained(string $output): void
    {
        $this->assertSame('dockerfile-no-from', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * How the accounts' own dockerd words a missing FROM, per Dockerfile content.
     *
     * @return array<string, array{string}>
     */
    public static function stageLessDockerfileProvider(): array
    {
        return [
            'empty' => ['failed to solve: the Dockerfile cannot be empty'],
            'comments only' => ["Dockerfile:1\n--------------------\n   1 | >>> # only a comment\n   2 |     \n--------------------\nfailed to solve: file with no instructions"],
            'arg only' => ['failed to solve: dockerfile contains no stages to build'],
        ];
    }

    /**
     * Azgaar/Fantasy-Map-Generator, as logged: the Dockerfile copies `src` but not the `docs` tree that
     * `src/services/release-notes.ts` imports its changelog from, so Vite resolves nothing there.
     */
    public function test_a_vite_build_import_the_dockerfile_left_out_names_the_file(): void
    {
        $output = "#15 19.24 error during build:\n"
            . "#15 19.24 Build failed with 3 errors:\n"
            . "#15 19.24 [UNRESOLVED_IMPORT] Could not resolve '../../docs/wiki/Changelog.md?raw' in src/services/release-notes.ts\n"
            . "#15 ERROR: process \"/bin/sh -c npm run build\" did not complete successfully: exit code: 1\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('vite-unresolved-import', $match['rule'] ?? null);
        $this->assertStringContainsString("cannot resolve `../../docs/wiki/Changelog.md?raw`", $match['message'] ?? '');
        $this->assertStringContainsString('`src/services/release-notes.ts` imports', $match['message'] ?? '');
        $this->assertStringContainsString('copies only part of the repository', $match['message'] ?? '');
    }

    /** Vite 5 and 6 print Rollup's wording, and the import-analysis plugin its own: both name the same two files. */
    #[DataProvider('unresolvedImportProvider')]
    public function test_each_bundlers_unresolved_import_wording_is_named(string $output, string $module, string $file): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('vite-unresolved-import', $match['rule'] ?? null);
        $this->assertStringContainsString("cannot resolve `{$module}`", $match['message'] ?? '');
        $this->assertStringContainsString("`{$file}` imports", $match['message'] ?? '');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unresolvedImportProvider(): array
    {
        return [
            'rollup' => [
                "error during build:\n[rollup]: Could not resolve \"./widgets/Chart\" from \"src/pages/Dashboard.tsx\"\n",
                './widgets/Chart',
                'src/pages/Dashboard.tsx',
            ],
            'import-analysis plugin' => [
                '[plugin:vite:import-analysis] Failed to resolve import "./utils/format" from "src/main.ts". Does the file exist?',
                './utils/format',
                'src/main.ts',
            ],
        ];
    }

    /** A package nothing installed is a dependency to declare, not a file the Dockerfile left out: that is another rule's. */
    public function test_an_unresolved_package_is_not_a_dockerfile_copy_problem(): void
    {
        $output = "error during build:\n[UNRESOLVED_IMPORT] Could not resolve 'left-pad' in src/main.ts";
        $match = DeployFailureExplainer::match($output);

        $this->assertNotSame('vite-unresolved-import', $match['rule'] ?? null);
    }

    /** The deploy's own refusal, whose sentence the rule reports as it is: it is what the log then shows. */
    public function test_the_deploys_own_missing_bind_sentence_keeps_its_rule(): void
    {
        $sentence = 'The compose file binds `caddy-config/Caddyfile` onto `/etc/caddy/Caddyfile`, and the project '
            . 'has no `caddy-config/Caddyfile`: Docker creates a directory in its place, which cannot be mounted '
            . 'over a file. Add `caddy-config/Caddyfile` to the project — often by copying the example the '
            . 'repository ships — then deploy again.';

        $this->assertSame(
            ['rule' => 'bind-file-missing', 'message' => $sentence],
            DeployFailureExplainer::match($sentence)
        );
    }

    /**
     * github.com/superserve-ai/superserve, Engine 2.3.0: the project's turbo build enters a Python workspace package whose script calls
     * `uv`, which neither `oven/bun:1` nor a Node image carries. Monitoring: signature `error: script "build" exited with code 127`,
     * `explained: false`.
     */
    public function test_a_build_program_the_image_lacks_is_named(): void
    {
        $output = "@superserve/python-sdk:build: $ uv build --package superserve\n"
            . "@superserve/python-sdk:build: /usr/bin/bash: line 1: uv: command not found\n"
            . "@superserve/python-sdk:build: error: script \"build\" exited with code 127\n"
            . "ERROR  run failed: command  exited (127)";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('`uv`', $match['message']);
        $this->assertStringContainsString('exit code 127', $match['message']);
    }

    /**
     * The dash form of the same line, and a script whose `#!/usr/bin/env node` shebang the Bun image cannot resolve —
     * github.com/Dicklesworthstone/agentic_coding_flywheel_setup printed `env: 'node': No such file or directory`.
     */
    #[DataProvider('missingCommandProvider')]
    public function test_each_way_a_shell_reports_a_missing_program_names_it(string $output, string $binary): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringContainsString("`{$binary}`", $match['message']);
    }

    /** @return array<string, array{string, string}> */
    public static function missingCommandProvider(): array
    {
        return [
            'dash' => ['sh: 1: uv: not found', 'uv'],
            'bash line' => ['bash: line 1: uv: command not found', 'uv'],
            'zsh' => ['command not found: pnpm', 'pnpm'],
            'env shebang' => ["@acfs/web build: env: 'node': No such file or directory", 'node'],
            'bun exec' => ['error: Executable not found in $PATH: "make"', 'make'],
        ];
    }

    /**
     * github.com/magic-akari/lrc-maker, Engine 2.5.3, December 2026: the repository's own Dockerfile runs `corepack enable` in a
     * stage FROM node:lts, which moved to Node 26, and the official images ship corepack only up to Node 24. A panelalpha.yaml
     * image cannot change what that FROM line pulls. Monitoring: rule build-command-missing, fingerprint 4e32a937.
     */
    public function test_corepack_missing_in_a_repository_dockerfile_on_a_floating_node_tag_names_the_dropped_tool(): void
    {
        $output = "#11 [builder 4/6] RUN corepack enable\n"
            ."#11 0.462 /bin/sh: 1: corepack: not found\n"
            ."#11 ERROR: process \"/bin/sh -c corepack enable\" did not complete successfully: exit code: 127\n"
            ."------\n"
            ." > [builder 4/6] RUN corepack enable:\n"
            ."0.462 /bin/sh: 1: corepack: not found\n"
            ."------\n"
            ."Dockerfile:5\n";
        $context = "#7 [builder 1/6] FROM docker.io/library/node:lts@sha256:0123abcd\n"
            ."#5 [stage-1 1/3] FROM docker.io/library/nginx:alpine@sha256:4567ef01\n"
            .$output;

        $match = DeployFailureExplainer::match($output, $context);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringContainsString("The project's Dockerfile runs `corepack` in a stage built FROM node:lts", $match['message']);
        $this->assertStringContainsString('no longer ship corepack since Node 25, and the `lts` tag now points at such a release', $match['message']);
        $this->assertStringContainsString('`RUN npm install -g corepack` before `corepack enable`', $match['message']);
        $this->assertStringNotContainsString('panelalpha.yaml', $match['message']);
    }

    /**
     * github.com/camptocamp/terraboard (compose), same night: `yarn install` in the `node-builder` stage FROM node:lts, while a Go
     * stage was still building. The Go stage's FROM must not be read as the failed step's image.
     */
    public function test_yarn_missing_in_a_named_node_stage_of_a_compose_build_names_node_26(): void
    {
        $output = "#14 [node-builder 5/6] RUN yarn install\n"
            ."#14 0.810 /bin/sh: 1: yarn: not found\n"
            ."#14 ERROR: process \"/bin/sh -c yarn install\" did not complete successfully: exit code: 127\n"
            ."------\n"
            ."> [node-builder 5/6] RUN yarn install:\n"
            ."0.810 /bin/sh: 1: yarn: not found\n"
            ."------\n"
            ."Dockerfile:10\n";
        $context = "#6 [builder 1/4] FROM docker.io/library/golang:1.21@sha256:89abcdef\n"
            ."#7 [node-builder 1/6] FROM docker.io/library/node:lts@sha256:0123abcd\n"
            .$output;

        $message = DeployFailureExplainer::match($output, $context)['message'] ?? '';

        $this->assertStringContainsString('in a stage built FROM node:lts', $message);
        $this->assertStringContainsString('no longer ship yarn since Node 26', $message);
        $this->assertStringContainsString('`RUN npm install -g yarn`', $message);
        $this->assertStringContainsString('FROM node:24', $message);
    }

    /** A Node major that still ships the tool is not the dropped-tool case: the generic Dockerfile sentence stays. */
    public function test_a_node_major_that_still_ships_yarn_gets_the_generic_dockerfile_sentence(): void
    {
        $output = "> [2/4] RUN yarn install:\n0.810 /bin/sh: 1: yarn: not found\n------\nDockerfile:3\n";
        $context = "#4 [1/4] FROM docker.io/library/node:22-alpine@sha256:0123abcd\n".$output;

        $message = DeployFailureExplainer::match($output, $context)['message'] ?? '';

        $this->assertStringContainsString("The project's Dockerfile runs `yarn` in an image that does not have it", $message);
        $this->assertStringNotContainsString('Node 26', $message);
    }

    /**
     * Any other program missing in the repository's Dockerfile: the image comes from its FROM line, so the advice is the
     * Dockerfile, never a panelalpha.yaml image.
     */
    public function test_a_program_missing_in_a_repository_dockerfile_points_at_its_from_line(): void
    {
        $output = "> [app 3/5] RUN pip install -r requirements.txt:\n0.300 /bin/sh: 1: pip: not found\n------\nContainerfile:7\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringContainsString("The project's Containerfile runs `pip` in an image that does not have it", $match['message']);
        $this->assertStringContainsString("the Containerfile's FROM line", $match['message']);
        $this->assertStringNotContainsString('panelalpha.yaml', $match['message']);
    }

    /** The engine's own generated Dockerfile keeps the panelalpha.yaml advice: there the engine chose the image. */
    public function test_a_program_missing_in_the_engines_generated_dockerfile_keeps_the_image_advice(): void
    {
        $output = "> [stage-0 7/9] RUN bun run build:\n1.000 /bin/sh: 1: dotenv: not found\n------\n".DockerfileBuilder::FILENAME.":13\n";

        $message = DeployFailureExplainer::match($output)['message'] ?? '';

        $this->assertStringContainsString('The build calls `dotenv`', $message);
        $this->assertStringContainsString('panelalpha.yaml', $message);
    }

    /** git keeps its own sentence: it is the one the engine can pre-empt by choosing an image. */
    public function test_a_missing_git_keeps_its_own_rule(): void
    {
        $this->assertSame('git-binary-missing', DeployFailureExplainer::match('error: Executable not found in $PATH: "git"')['rule'] ?? null);
    }

    /**
     * `npm ci` for a Nuxt project could not read a tarball from
     * the mirror the repository's own package-lock.json pins, and the log quoted npm's block with no cause.
     */
    public function test_a_dependency_the_mirror_would_not_serve_names_the_registry_the_project_pins(): void
    {
        $output = <<<'OUT'
Host build image: node:22-bookworm-slim
npm error code ECONNRESET
npm error syscall read
npm error errno ECONNRESET
npm error network request to https://registry.npmmirror.com/@parcel/watcher-wasm/-/watcher-wasm-2.5.6.tgz failed, reason: read ECONNRESET
npm error network This is a problem related to network connectivity.
npm error network In most cases you are behind a proxy or have bad network settings.
npm error A complete log of this run can be found in: /var/cache/pa-js/npm/_logs/2026-11-25T19_52_18_054Z-debug-0.log
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-download-failed', $match['rule']);
        $this->assertStringContainsString('The dependency `@parcel/watcher-wasm` from registry.npmmirror.com', $match['message']);
        $this->assertStringContainsString('(read ECONNRESET)', $match['message']);
        $this->assertStringContainsString("the project's own lockfile", $match['message']);
        $this->assertStringContainsString('point the lockfile at a registry the server can reach', $match['message']);
    }

    /** npm's own registry is nobody's setting, so the sentence must not send the reader to their lockfile. */
    public function test_a_dropped_connection_to_the_default_registry_is_a_network_failure(): void
    {
        $output = "npm error code EAI_AGAIN\n"
            ."npm error network request to https://registry.npmjs.org/next/-/next-15.0.3.tgz failed, reason: getaddrinfo EAI_AGAIN registry.npmjs.org\n"
            .'npm error network This is a problem related to network connectivity.';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-download-failed', $match['rule']);
        $this->assertStringContainsString('The dependency `next` from registry.npmjs.org', $match['message']);
        $this->assertStringContainsString('(getaddrinfo EAI_AGAIN registry.npmjs.org)', $match['message']);
        $this->assertStringContainsString('the server cannot reach that address', $match['message']);
        $this->assertStringNotContainsString('lockfile', $match['message']);
    }

    #[DataProvider('packageManagerDownloadFailureProvider')]
    public function test_each_package_manager_words_a_failed_download_differently(string $output, string $package, string $host): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('dependency-download-failed', $match['rule'] ?? null);
        $this->assertStringContainsString("The dependency `{$package}` from {$host}", $match['message']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function packageManagerDownloadFailureProvider(): array
    {
        return [
            'pnpm metadata' => [
                'ERR_PNPM_META_FETCH_FAIL GET https://registry.npmjs.org/vite: request to https://registry.npmjs.org/vite failed, reason: read ECONNRESET',
                'vite',
                'registry.npmjs.org',
            ],
            'pnpm tarball' => [
                'ERR_PNPM_FETCH_ECONNRESET GET https://registry.npmjs.org/typescript/-/typescript-5.9.2.tgz: request to https://registry.npmjs.org/typescript/-/typescript-5.9.2.tgz failed, reason: read ECONNRESET',
                'typescript',
                'registry.npmjs.org',
            ],
            'yarn 1' => [
                'error An unexpected error occurred: "https://registry.yarnpkg.com/rxjs/-/rxjs-6.5.5.tgz: ESOCKETTIMEDOUT".',
                'rxjs',
                'registry.yarnpkg.com',
            ],
        ];
    }

    /** A refusal is not a download that failed: a 404 keeps the rule it already had. */
    public function test_a_package_the_registry_does_not_have_is_not_a_network_failure(): void
    {
        $output = "npm error code E404\n"
            ."npm error network request to https://registry.npmjs.org/gone/-/gone-1.0.0.tgz failed, reason: 404 Not Found\n"
            .'npm error A complete log of this run can be found in: /var/cache/pa-js/npm/_logs/x-debug-0.log';

        $this->assertNotSame('dependency-download-failed', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * antiwork/gumroad, as logged: `$app/utils/routes` is an alias Rolldown resolves to a path, and the file there is
     * written by a Rails task (`rails js:export`) and ignored by git, so the asset build finds nothing to load.
     */
    public function test_a_vite_build_that_cannot_load_a_generated_file_names_it_and_its_importer(): void
    {
        $output = <<<'OUT'
#18 164.2 error during build:
#18 164.2 Build failed with 1 error:
#18 164.2
#18 164.2 [UNLOADABLE_DEPENDENCY] Could not load app/javascript/utils/routes
#18 164.2    ╭─[ app/javascript/data/view_event.ts:4:25 ]
#18 164.2    │
#18 164.2  4 │ import * as Routes from '$app/utils/routes';
#18 164.2    │                         ─────────┬─────────
#18 164.2    │                                  ╰─────────── No such file or directory (os error 2)
#18 164.2 ───╯
#18 164.2
#18 164.2     at aggregateBindingErrorsIntoJsError (file:///app/node_modules/rolldown/dist/shared/error-Dsqzw0Oa.mjs:49:18)
#18 164.2     at async CAC.<anonymous> (file:///app/node_modules/vite/dist/node/cli.js:780:3) {
#18 164.2   errors: [Getter/Setter]
#18 164.2 }
#18 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('vite-unloadable-dependency', $match['rule'] ?? null);
        $this->assertStringContainsString('cannot load `app/javascript/utils/routes`', $match['message'] ?? '');
        $this->assertStringContainsString('`app/javascript/data/view_event.ts` imports', $match['message'] ?? '');
        $this->assertStringContainsString('generated before the build', $match['message'] ?? '');
    }

    /** Without the importer's frame the path alone is still named. */
    public function test_an_unloadable_dependency_without_its_importer_names_the_path(): void
    {
        $output = "[UNLOADABLE_DEPENDENCY] Could not load src/generated/api\nNo such file or directory (os error 2)\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('vite-unloadable-dependency', $match['rule'] ?? null);
        $this->assertStringContainsString('cannot load `src/generated/api`:', $match['message'] ?? '');
    }

    /** A package's own file an install left out, or a load that failed for another reason, is not a file the project lacks. */
    #[DataProvider('notAMissingProjectFileProvider')]
    public function test_an_unloadable_dependency_that_is_not_a_missing_project_file_is_not_named(string $output): void
    {
        $this->assertNotSame('vite-unloadable-dependency', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notAMissingProjectFileProvider(): array
    {
        return [
            'inside node_modules' => [
                "[UNLOADABLE_DEPENDENCY] Could not load node_modules/some-lib/dist/index.mjs\nNo such file or directory (os error 2)\n",
            ],
            'another reason' => [
                "[UNLOADABLE_DEPENDENCY] Could not load src/assets/logo.svg\n╭─[ src/App.tsx:1:18 ]\nPermission denied (os error 13)\n",
            ],
        ];
    }

    /**
     * remux: a Tauri desktop member of the workspace probes pkg-config for
     * `gdk-3.0 >= 3.22`. Installing GTK would not make the project deployable — the binary opens a window — so the
     * message has to say that instead of naming a package to apt-get.
     */
    public function test_a_desktop_window_library_is_named_as_a_desktop_app_not_a_package_to_install(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `gdk-sys v0.18.2`
        Caused by:
          process didn't exit successfully: `/app/target/release/build/gdk-sys/1aff4e379d38c557/out/build_script_build` (exit status: 1)
          --- stderr
          pkg-config exited with status code 1
          > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags gdk-3.0 'gdk-3.0 >= 3.22'
          The system library `gdk-3.0` required by crate `gdk-sys` was not found.
          The file `gdk-3.0.pc` needs to be installed and the PKG_CONFIG_PATH environment variable must contain its parent directory.
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-desktop-toolkit', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `gdk-sys` needs the GDK 3 window library', $match['message']);
        $this->assertStringContainsString('(`gdk-3.0`)', $match['message']);
        $this->assertStringContainsString('runs headless', $match['message']);
        $this->assertStringNotContainsString('needs the system library `gdk-3.0` with its development headers', $match['message']);
    }

    /**
     * luma-webos-launcher: the same probe for `sdl2`. The old wording of pkg-config-rs names the
     * library the same way, and SDL2 is the same verdict — a window, not a server.
     */
    public function test_a_desktop_toolkit_probed_in_the_older_wording_is_recognised(): void
    {
        $output = "error: failed to run custom build command for `sdl2-sys v0.38.0`\n"
            . "could not find system library 'sdl2' required by the 'sdl2-sys' crate\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-desktop-toolkit', $match['rule'] ?? null);
        $this->assertStringContainsString('needs the SDL2 window and input library', $match['message']);
    }

    /**
     * whelk: a Cargo workspace whose `linux` member is a GTK 4 client. Cargo runs the `-sys` build scripts in parallel,
     * and here `pango-sys` failed first, so the probe names Pango and not `gtk4`. The answer is the same desktop one
     * (exclude the desktop member), not "install pango from a Dockerfile", which would only move the failure to `gtk4`.
     */
    public function test_a_gtk_stack_library_probed_before_gtk_itself_is_named_as_a_desktop_app(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `pango-sys v0.22.0`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/pango-sys-aed5a7c4957f48e2/build-script-build` (exit status: 1)
        --- stdout
        cargo:rerun-if-changed=/var/cache/pa-js/cargo/registry/src/index.crates.io-1949cf8c6b5b557f/pango-sys-0.22.0/Cargo.toml
        cargo:rerun-if-env-changed=PANGO_NO_PKG_CONFIG
        cargo:rerun-if-env-changed=PKG_CONFIG_PATH
        cargo:warning=
        pkg-config exited with status code 1
        > PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags pango 'pango >= 1.50'
        pkg-config output:
        Package pango was not found in the pkg-config search path.
        Perhaps you should add the directory containing `pango.pc'
        to the PKG_CONFIG_PATH environment variable
        Package 'pango', required by 'virtual:world', not found
        The system library `pango` required by crate `pango-sys` was not found.
        The file `pango.pc` needs to be installed and the PKG_CONFIG_PATH environment variable must contain its parent directory.
        The PKG_CONFIG_PATH environment variable is not set.
        HINT: if you have installed the library, try setting PKG_CONFIG_PATH to the directory containing `pango.pc`.
        warning: build failed, waiting for other jobs to finish...
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-desktop-toolkit', $match['rule'] ?? null);
        $this->assertStringContainsString(
            'The Rust dependency `pango-sys` needs Pango, the text layout library of the GTK desktop stack (`pango`)',
            $match['message']
        );
        $this->assertStringContainsString('exclude the desktop member', $match['message']);
        $this->assertStringNotContainsString('needs the system library `pango`', $match['message']);
    }

    /**
     * The other GTK libraries `rust:1-bookworm` lacks fail the same way when their build script runs first: ATK under
     * GTK 3, Graphene under GTK 4. cairo and gdk-pixbuf are in the image and never get here.
     */
    #[DataProvider('gtkStackProbeProvider')]
    public function test_the_other_gtk_stack_libraries_are_named_as_desktop_apps(string $crate, string $library, string $named): void
    {
        $output = "error: failed to run custom build command for `{$crate}`\n"
            . "The system library `{$library}` required by crate `{$crate}` was not found.\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-desktop-toolkit', $match['rule'] ?? null);
        $this->assertStringContainsString("needs {$named} (`{$library}`)", $match['message']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function gtkStackProbeProvider(): array
    {
        return [
            'atk-sys' => ['atk-sys', 'atk', 'ATK, the accessibility toolkit of GTK 3'],
            'graphene-sys' => ['graphene-sys', 'graphene-gobject-1.0', 'Graphene, the geometry library of GTK 4\'s renderer'],
            'pangocairo-sys' => ['pangocairo-sys', 'pangocairo', 'Pango, the text layout library of the GTK desktop stack'],
        ];
    }

    /**
     * Dalaran: `.cargo/config.toml` sets `PYO3_CONFIG_FILE = { value = "dalaran_py/pyo3-build.cfg", relative = true }`,
     * a file only the project's pixi task writes. The message names the variable and the file, not "its build script failed".
     */
    public function test_a_pyo3_config_file_the_project_generates_itself_is_named(): void
    {
        $output = <<<'OUT'
        error: failed to run custom build command for `pyo3-build-config v0.28.3`
        Caused by:
        process didn't exit successfully: `/app/target/release/build/pyo3-build-config-6d39c6892db50a2d/build-script-build` (exit status: 1)
        --- stdout
        cargo:rerun-if-env-changed=PYO3_CONFIG_FILE
        cargo:rerun-if-changed=/app/dalaran_py/pyo3-build.cfg
        --- stderr
        error: failed to parse contents of PYO3_CONFIG_FILE
        caused by:
        - 0: failed to open PyO3 config file at /app/dalaran_py/pyo3-build.cfg
        - 1: No such file or directory (os error 2)
        warning: build failed, waiting for other jobs to finish...
        OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-pyo3-config-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('sets `PYO3_CONFIG_FILE` to `dalaran_py/pyo3-build.cfg`', $match['message']);
        $this->assertStringContainsString('Commit the generated file', $match['message']);
    }

    /** A library that is not a window toolkit keeps the install-package advice. */
    public function test_a_library_outside_the_desktop_set_keeps_the_system_library_message(): void
    {
        $output = "error: failed to run custom build command for `libheif-sys v5.3.1+1.23.1`\n"
            . "The system library `libheif` required by crate `libheif-sys` was not found.\n";

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
    }

    /**
     * gproxy: btls-sys with `prefix-symbols` builds BoringSSL and regenerates its symbol list
     * with "go run ./util/pregenerate". btls 0.5.6 rev 609f955e fails with `can't run go: No such file or directory`,
     * and bookworm's golang-go 1.19 then answers `invalid go version '1.25.8': must match format 1.23`.
     */
    public function test_a_boringssl_prefix_symbol_build_names_the_go_toolchain_it_needs(): void
    {
        $noGo = <<<'OUT'
        error: failed to run custom build command for `btls-sys v0.5.6 (https://github.com/0x676e67/btls?rev=609f955e#609f955e)`
        Caused by:
          process didn't exit successfully: `/app/target/release/build/btls-sys/29e02d71a7a69abc/out/build_script_build` (exit status: 101)
          --- stderr
          boring-sys failed: could not generate BoringSSL's prefixed symbol list: can't run go: No such file or directory (os error 2)
        OUT;

        $match = DeployFailureExplainer::match($noGo);
        $this->assertSame('rust-build-script-boringssl-prefix', $match['rule'] ?? null);
        $this->assertStringContainsString('Go toolchain', $match['message']);
        $this->assertStringContainsString('`prefix-symbols`', $match['message']);
        $this->assertStringNotContainsString('its build script failed', $match['message']);

        $tooOld = "  go: errors parsing go.mod:\n"
            ."  /work/probe/target/debug/build/btls-sys/65207146b451a407/out/prefix-symbol-generator/go.mod:3: "
            ."invalid go version '1.25.8': must match format 1.23\n"
            ."  boring-sys failed: could not generate BoringSSL's prefixed symbol list: cd \"/work/out/prefix-symbol-generator\" "
            ."&& \"go\" \"run\" \"./util/pregenerate\" \"include/openssl/prefix_symbols.h\" exited with status: 1\n";

        $this->assertSame('rust-build-script-boringssl-prefix', DeployFailureExplainer::match($tooOld)['rule'] ?? null);
    }

    /**
     * github.com/programmerbnd/DraftScope and DraftSpiral: Cargo.toml declares `[[bench]] name = "benchmarks"` with
     * no benches file, so cargo refuses the manifest before building anything.
     */
    public function test_a_declared_cargo_target_the_repository_lacks_names_the_entry_and_the_file(): void
    {
        $output = <<<'OUT'
error: Cargo.toml: can't find `benchmarks` bench at `benches/benchmarks.rs` or `benches/benchmarks/main.rs`. Please specify bench.path if you want to use a non-default path.
error: could not parse `draftscope` (manifest) due to 1 previous error
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-manifest-target-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('declares a `benchmarks` bench target', $match['message']);
        $this->assertStringContainsString('no `benches/benchmarks.rs` nor `benches/benchmarks/main.rs`', $match['message']);
        $this->assertStringContainsString('`bench.path`', $match['message']);
        $this->assertStringContainsString('remove the `[[bench]]` entry', $match['message']);
    }

    public function test_a_cargo_target_with_an_explicit_path_outside_the_defaults_is_named(): void
    {
        $output = <<<'OUT'
error: Cargo.toml: can't find `draftscope` bin at `src/bin/draftscope.rs`. Please specify bin.path if you want to use a non-default path.
error: could not parse `draftscope` (manifest) due to 1 previous error
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('rust-manifest-target-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('`draftscope` bin target', $match['message']);
        $this->assertStringContainsString('no `src/bin/draftscope.rs`:', $match['message']);
        $this->assertStringContainsString('`[[bin]]` entry', $match['message']);
    }

    /**
     * Every sentence {@see ArchiveSafety} refuses an archive with, as the deploy's own error carries it
     * (measured on a fresh 2.5.0 install: "Error: Archive contains a path outside the project directory.").
     * Without a rule each of them reached Monitoring as an unexplained error, one problem group per sentence.
     */
    #[DataProvider('archiveRefusals')]
    public function test_explains_an_archive_the_safety_checks_refused(string $message): void
    {
        $match = DeployFailureExplainer::match($message);

        $this->assertSame('archive-refused', $match['rule'] ?? null);
        $this->assertStringContainsString('The archive was refused before anything was unpacked: '.$message, $match['message']);
        $this->assertStringContainsString('Create it again from inside the folder the site should serve', $match['message']);
    }

    /** @return array<string, array{string}> */
    public static function archiveRefusals(): array
    {
        return [
            'traversal' => ['Archive contains a path outside the project directory.'],
            'absolute path' => ['Archive contains an absolute path.'],
            'invalid path' => ['Archive contains an invalid path.'],
        ];
    }

    /**
     * The refusals whose sentence does not start "Archive contains": each reached Monitoring unexplained even with
     * the rule above (a Unix-made zip with `a\b\index.html` arrived as its own problem group on 2.5.0). Their advice
     * is not "leave out a path": the archive needs packing again, or less in it. Too many entries and a link out of
     * the project do start "Archive contains", but "create it again from inside the folder" fixes neither: the first
     * needs fewer files, the second that one link removed (problem group 091018382eb4292a, 2.5.1). Nor does it fix a
     * special file, which sits inside the project folder, a hard link to a later or missing member, or a name too long
     * to store; the last two reached Monitoring unexplained, as the rule did not know their sentences. A name unzip
     * would rename (a control character, byte 0xff, a trailing ";1") is inside the folder too: it needs renaming.
     */
    #[DataProvider('archiveRefusalsWithOwnAdvice')]
    public function test_explains_an_archive_refusal_that_needs_another_archive(string $message, string $advice): void
    {
        $match = DeployFailureExplainer::match('Deploy failed: '.$message);

        $this->assertSame('archive-refused', $match['rule'] ?? null);
        $this->assertStringContainsString('The archive was refused before anything was unpacked: '.$message, $match['message']);
        $this->assertStringContainsString($advice, $match['message']);
        $this->assertStringNotContainsString('Create it again from inside the folder', $match['message']);
    }

    /** @return array<string, array{string, string}> */
    public static function archiveRefusalsWithOwnAdvice(): array
    {
        return [
            'backslash member names' => [
                'Archive uses backslashes in file names, which would be extracted as part of each name rather than as folders; re-create it with forward slashes.',
                'Pack the project folder again with a standard zip tool',
            ],
            'unreadable member' => [
                'Archive lists a member whose type or size cannot be read, as a zip made on VMS or an Amiga does; re-create it on Windows, macOS or Linux.',
                'Pack the project folder again with a standard zip tool',
            ],
            'unpacked size cap' => [
                'Archive unpacks to more than 2048 MB, which is more than this server accepts.',
                'Leave out what the deploy installs or builds itself',
            ],
            'unpacked size ratio' => [
                'Archive unpacks to more than 200 times its own size, which is more than this server accepts.',
                'Leave out what the deploy installs or builds itself',
            ],
            'too many entries' => [
                'Archive contains too many entries.',
                'An archive may hold at most 100,000 files and folders. Leave out what the deploy installs or builds itself',
            ],
            'symlink out of the archive' => [
                'Archive contains a symbolic link, which could redirect extraction outside the project directory.',
                'Remove that link from the archive, or replace it with a copy of the file or folder it points to.',
            ],
            'special file' => [
                'Archive contains a special file, which cannot be hosted.',
                'remove the pipe, socket or device file from the project folder',
            ],
            'hard link to a member not stored before it' => [
                'Archive contains a hard link to a file that is not stored before it in the archive, which cannot be hosted.',
                'so each hard link is stored as an ordinary copy of its file: as a .zip, or with `tar --hard-dereference`.',
            ],
            'name longer than NAME_MAX' => [
                'Archive contains a file or folder name longer than 255 bytes, which cannot be stored; shorten it and create the archive again.',
                'such a name reaches the limit with fewer characters.',
            ],
            'a name unzip would rename' => [
                'Archive contains a file name unzip would rename on extraction, such as one with a control character, byte 0xff or a trailing ";1".',
                'Rename that file or folder in the project so its name has only printable characters',
            ],
        ];
    }

    /** The deploy log prefixes the error line with `Deploy failed: `, and Monitoring receives both shapes. */
    public function test_explains_an_archive_refusal_quoted_after_the_deploy_failed_prefix(): void
    {
        $match = DeployFailureExplainer::match('Deploy failed: Archive contains a path outside the project directory.');

        $this->assertSame('archive-refused', $match['rule'] ?? null);
        $this->assertStringNotContainsString('Deploy failed: Archive', $match['message']);
    }

    /**
     * A build that merely prints the sentence is not this refusal: the engine's own error starts the line, so only
     * a line beginning with it is claimed (a project cannot make its deploy be explained as an archive refusal).
     */
    public function test_a_build_output_line_quoting_the_sentence_is_not_an_archive_refusal(): void
    {
        $output = "#9 1.267 Archive contains a path outside the project directory.\n"
            .'failed to solve: process "/bin/sh -c unzip app.zip" did not complete successfully: exit code: 1';

        $this->assertNotSame('archive-refused', DeployFailureExplainer::match($output)['rule'] ?? null);

        $quoted = "#9 1.267 Archive uses backslashes in file names, which would be extracted as part of each name rather than as folders; re-create it with forward slashes.\n"
            .'failed to solve: process "/bin/sh -c unzip app.zip" did not complete successfully: exit code: 1';
        $this->assertNotSame('archive-refused', DeployFailureExplainer::match($quoted)['rule'] ?? null);
    }

    /**
     * A pull with the `ff` strategy after the branch was force-pushed, as the deploy's own error carries it
     * (Monitoring problem group 1e9ee6c43b4f43af, Engine 2.5.0): without a rule it reached Monitoring unexplained,
     * though the engine refused on purpose and nothing changed.
     */
    public function test_explains_a_pull_refused_on_diverged_history(): void
    {
        $error = 'Could not change the checkout: Cannot fast-forward: the local branch and origin/main have diverged '
            .'(the remote history was rewritten, or this checkout has commits the remote does not). Nothing was changed. '
            .'Use strategy `force` to reset to the remote, or `push_first` to merge and push.';

        foreach ([$error, 'Deploy failed: '.$error] as $output) {
            $match = DeployFailureExplainer::match($output);

            $this->assertSame('checkout-refused', $match['rule'] ?? null);
            $this->assertStringContainsString("the server's checkout and origin/main have diverged, after a force push or rebase", $match['message']);
            $this->assertLessThanOrEqual(600, strlen($match['message']), 'telemetry cuts a message at 600 bytes');
            $this->assertStringContainsString('`force` strategy', $match['message']);
            $this->assertStringContainsString('`push_first`', $match['message']);
        }
    }

    /** The other refusals of the same checkout change: local edits the pull or the branch change would overwrite. */
    #[DataProvider('checkoutRefusalsOverLocalChanges')]
    public function test_explains_a_checkout_change_refused_over_local_changes(string $error, string $advice): void
    {
        $match = DeployFailureExplainer::match('Deploy failed: Could not change the checkout: '.$error);

        $this->assertSame('checkout-refused', $match['rule'] ?? null);
        $this->assertStringContainsString($advice, $match['message']);
        $this->assertStringNotContainsString('force push', $match['message']);
        $this->assertStringNotContainsString('index.html', $match['message']);
    }

    /** @return array<string, array{string, string}> */
    public static function checkoutRefusalsOverLocalChanges(): array
    {
        return [
            'pull over local changes' => [
                'Cannot fast-forward: the pull would overwrite local changes at: index.html, css/site.css. Nothing was changed. '
                    .'Commit, stash or remove them, or use strategy `force`.',
                'are also changed by the incoming commits. Commit and push the server\'s changes',
            ],
            'branch change over a dirty tree' => [
                'Working tree is dirty: local changes at index.html. Nothing was changed. Commit and push them, or remove '
                    .'them, before changing the branch.',
                'then change the branch again.',
            ],
        ];
    }

    /** Only the engine's own sentence at the start of a line is this refusal; a build that prints git's wording is not. */
    public function test_a_build_output_line_quoting_a_checkout_refusal_is_not_one(): void
    {
        $output = "#7 0.912 Cannot fast-forward: the local branch and origin/main have diverged
"
            .'failed to solve: process "/bin/sh -c git pull --ff-only" did not complete successfully: exit code: 1';

        $this->assertNotSame('checkout-refused', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    public function test_a_withdrawn_repository_says_no_tag_of_it_can_be_pulled(): void
    {
        $output = <<<'OUT'
Fetching base image minio/minio:latest
Could not get minio/minio:latest into the account: Error response from daemon: failed to resolve reference "docker.io/minio/minio:latest": docker.io/minio/minio:latest: not found
Starting application (docker compose up -d)
Image minio/minio:latest Error failed to resolve reference "docker.io/minio/minio:latest": docker.io/minio/minio:latest: not found
Error response from daemon: failed to resolve reference "docker.io/minio/minio:latest": docker.io/minio/minio:latest: not found
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('base-image-not-found', $match['rule'] ?? null);
        $this->assertSame(
            'The base image minio/minio:latest could not be downloaded: its registry says it does not exist. That tag or '
                .'repository was never published or has been removed, so the project has to name one that exists. If the '
                .'image\'s repository page is gone as well, the publisher has withdrawn it: no tag of it can be pulled and '
                .'the service needs an equivalent image.',
            $match['message'] ?? null
        );
    }

    /**
     * The account's own files fill its quota: the root broker cannot hand its relay socket to the confined docker
     * client and answers the bare kernel error, which reached the deploy as "Failed to start app: pa-root: Disk quota
     * exceeded" (Monitoring problem group f6e0c317931f7765). The same EDQUOT comes back from a build step writing as
     * the account, and from `chown` of a file to it.
     */
    #[DataProvider('accountQuotaExceeded')]
    public function test_an_account_at_its_quota_is_named_with_its_limit(string $output): void
    {
        $match = DeployFailureExplainer::match($output);

        $this->assertSame('account-quota-full', $match['rule'] ?? null);
        $this->assertSame(
            'The project has reached its disk limit or its file (inode) limit, so the account can take no more data '
                .'or files and nothing could be written: the deploy stopped. Raise the project\'s disk limit or its inode '
                .'limit, or remove files from the project, then deploy again.',
            $match['message'] ?? null
        );
    }

    /** @return array<string, array{0: string}> */
    public static function accountQuotaExceeded(): array
    {
        return [
            'broker relay socket' => ["Starting application (docker compose up -d)\npa-root: Disk quota exceeded\n"],
            'chown to the account' => ["[Errno 122] Disk quota exceeded: '/run/panelalpha-compose/app-1a2b3c4d/docker.sock'"],
            'chown in a build step' => ['chown: changing ownership of \'/app/data\': Disk quota exceeded'],
            'extractor' => ["tar: ./project/.env: Cannot open: Disk quota exceeded"],
        ];
    }

    /** A full host disk (ENOSPC) is the server's, not the account's quota. */
    public function test_a_full_host_disk_keeps_the_disk_full_rule(): void
    {
        $match = DeployFailureExplainer::match('write /var/lib/docker/tmp/x: no space left on device (errno=28)');

        $this->assertSame('disk-full', $match['rule'] ?? null);
    }

    /** @return array<string, array{list<string>}> */
    public static function repositoriesWithoutTheReleaseProvider(): array
    {
        return [
            'two vendors on Debian' => [['https://download.docker.com/linux/debian trixie', 'https://packages.gitlab.com/runner/gitlab-runner/debian trixie']],
            'two PPAs' => [['https://ppa.launchpadcontent.net/ondrej/php/ubuntu questing', 'https://ppa.launchpadcontent.net/deadsnakes/ppa/ubuntu questing']],
            'one vendor with and without a slash' => [['http://download.docker.com/linux/debian trixie', 'http://download.docker.com/linux/debian/ trixie']],
        ];
    }

    /** @param  list<string>  $repositories */
    #[DataProvider('repositoriesWithoutTheReleaseProvider')]
    public function test_several_third_party_repositories_without_the_release_are_not_an_end_of_life_release(array $repositories): void
    {
        $output = implode("\n", array_map(static fn (string $r): string => "#9 1.3 E: The repository '{$r} Release' does not have a Release file.", $repositories))
            ."\n#9 ERROR: process \"/bin/sh -c apt-get update\" did not complete successfully: exit code: 100";

        $this->assertNotSame('package-archive-gone', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /** The mirror is the distribution's, however its security archive is addressed. */
    public function test_a_mirrors_archive_and_its_security_archive_are_one(): void
    {
        $output = "#9 1.3 E: The repository 'https://mirrors.example.org/debian buster Release' does not have a Release file.\n"
            ."#9 1.3 E: The repository 'https://mirrors.example.org/debian-security buster/updates Release' does not have a Release file.\n"
            ."#9 1.3 E: The repository 'https://download.docker.com/linux/debian buster Release' does not have a Release file.";

        $this->assertStringContainsString('Debian 10 (buster)', DeployFailureExplainer::match($output)['message'] ?? '');
    }

    /** A frontend's `.env.production` is often committed and then excluded by `.dockerignore`, which has to be said. */
    public function test_a_missing_environment_file_a_repository_may_hold_names_dockerignore(): void
    {
        $match = DeployFailureExplainer::match('failed to solve: failed to compute cache key: failed to calculate checksum of ref '
            .'u8coats6oieh60tzgrj611y0r::5g54hfnverr439j1loddkidss: "/.env.production": not found');

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('.dockerignore excludes it', $match['message']);
        $this->assertStringContainsString('build without it', $match['message']);
        $this->assertStringNotContainsString('which is not in the repository', $match['message']);
        $this->assertStringNotContainsString('has to stay out', $match['message']);
    }
}
