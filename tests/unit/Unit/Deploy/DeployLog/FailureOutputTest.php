<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * The text a failure sentence is built from. A host build prints thousands of mostly advisory lines, so an early
 * recognised line such as "npm warn deprecated <package>" (galette, glpi, octobercms) must not become the headline.
 */
class FailureOutputTest extends TestCase
{
    public function test_the_failing_line_leads_not_an_advisory_one(): void
    {
        $output = <<<'OUT'
        npm warn deprecated rimraf@3.0.2: Rimraf versions prior to v4 are no longer supported
        npm warn deprecated glob@7.2.3: Glob versions prior to v9 are no longer supported
        <s> [webpack.Progress] 10% building
        Error: Cannot find module './semantic/tasks/build'
            at Function.Module._resolveFilename (internal/modules/cjs/loader.js:636:15)
        error Command failed with exit code 1.
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringStartsWith(
            'Error: Cannot find module',
            $selected,
            'the first line is what a failure sentence leads with'
        );
        $this->assertStringNotContainsString('npm warn deprecated', $selected);
        // What the failure said next is kept; it is usually the detail.
        $this->assertStringContainsString('_resolveFilename', $selected);
    }

    /**
     * typehero's host build: turbo prints the task's own error, prefixed with its task name, on stdout, and on stderr only its
     * telemetry banner and the task's exit, which led the failure reason.
     */
    public function test_a_turborepo_task_error_leads_not_turbos_exit_summary(): void
    {
        $reason = FailureOutput::fromStreams(self::TYPEHERO_STDERR, self::TYPEHERO_STDOUT);

        $this->assertStringStartsWith('web:build: Error: No GITHUB_ID has been provided.', $reason);
        $this->assertStringNotContainsString('telemetry', $reason);
        $this->assertStringNotContainsString('command finished with error', $reason);
        $this->assertStringStartsWith('web:build: Error: No GITHUB_ID has been provided.', FailureOutput::select($reason));
        $this->assertSame('build-env-missing', DeployFailureExplainer::match($reason)['rule'] ?? null);
        $this->assertStringContainsString('needs GITHUB_ID while it builds', (string) DeployFailureExplainer::explain($reason));
    }

    /**
     * github.com/yuanzui0728/Enclave: a Turborepo host build whose task fails on TypeScript errors. Turbo writes the task's
     * output to stdout under its `<package>:<task>: ` prefix and only its exit summaries to stderr; pnpm's `ELIFECYCLE` ends
     * stdout. The stderr names no cause, and the bare ELIFECYCLE line was reported as the whole failure (Monitoring grouped
     * every pnpm failure under `sig:elifecycle command failed with exit code <n>`), while the TypeScript error sat above it.
     */
    public function test_a_turborepo_typescript_error_leads_not_pnpms_exit_line(): void
    {
        $stderr = "\nAttention:\nTurborepo now collects completely anonymous telemetry regarding usage.\n"
            ."This information is used to shape the Turborepo roadmap and prioritize features.\n"
            ."You can learn more, including how to opt-out if you'd not like to participate in this anonymous program, by visiting the following URL:\n"
            ."https://turborepo.dev/docs/telemetry\n\n"
            ." ERROR  @yinjie/i18n#build: command (/app/packages/i18n) /tmp/corepack-bin/pnpm run build exited (1)\n"
            ." ERROR  run failed: command  exited (1)\n";
        $diagnostics = '';
        foreach (range(2596, 2612) as $line) {
            $diagnostics .= "@yinjie/i18n:build: src/runtime/surface-text-dictionaries-cloud-console.ts({$line},5): "
                ."error TS1117: An object literal cannot have multiple properties with the same name.\n";
        }
        $stdout = "Scope: all 16 workspace projects\n\n".$diagnostics
            ."@yinjie/i18n:build:  ELIFECYCLE  Command failed with exit code 2.\n"
            ."\n Tasks:    1 successful, 3 total\nCached:    0 cached, 3 total\n Time:    5.08s\nFailed:    @yinjie/i18n#build\n\n"
            ." ELIFECYCLE  Command failed with exit code 1.\n";

        $reason = FailureOutput::fromStreams($stderr, $stdout);

        $this->assertStringStartsWith(
            '@yinjie/i18n:build: src/runtime/surface-text-dictionaries-cloud-console.ts(2596,5): error TS1117:',
            $reason
        );
        $this->assertStringStartsWith('@yinjie/i18n:build: src/runtime/surface-text-dictionaries-cloud-console.ts(2596,5): error TS1117:', FailureOutput::select($reason));
        $this->assertStringNotContainsString('ELIFECYCLE', $reason);
        $this->assertStringNotContainsString('Turborepo now collects', $reason);
    }

    /** Next 16's newer wording of the same stop: Turbopack wraps the cause, so it sits below the line that leads. */
    public function test_a_wrapped_cause_still_names_the_variable_the_app_needs(): void
    {
        $output = "web:build: Error: Failed to collect configuration for /_not-found\n"
            ."web:build:     at ignore-listed frames {\n"
            ."web:build:   [cause]: Error: No GITHUB_ID has been provided.\n"
            ."web:build:       at module evaluation (.next/server/chunks/ssr/_1mr0doo._.js:412:60748)\n";

        $this->assertSame('build-env-missing', DeployFailureExplainer::match($output)['rule'] ?? null);
    }

    /**
     * ntfy's Makefile asks git for a version in a build context with no .git,
     * and those `fatal:` lines led the headline twelve lines above the reason.
     */
    public function test_a_go_toolchain_refusal_leads_not_gits_missing_repository(): void
    {
        $output = <<<'OUT'
        #40 [builder 34/34] RUN --mount=type=cache,target=/go/pkg/mod make VERSION=dev COMMIT=unknown cli-linux-server
        #40 0.688 fatal: not a git repository (or any of the parent directories): .git
        #40 0.690 fatal: not a git repository (or any of the parent directories): .git
        #40 0.695 mkdir -p server/docs server/site
        #40 0.697 touch server/docs/index.html server/site/app.html
        #40 0.707 # This is a target to build the CLI (including the server) manually.
        #40 0.709 # Use this for development, if you really don't want to install GoReleaser ...
        #40 0.709 mkdir -p dist/ntfy_linux_server server/docs
        #40 0.712 CGO_ENABLED=1 go build \
        #40 0.712 	-o dist/ntfy_linux_server/ntfy \
        #40 0.712 	-tags sqlite_omit_load_extension,osusergo,netgo \
        #40 0.712 	-ldflags \
        #40 0.712 	"-linkmode=external -extldflags=-static -s -w -X main.version=dev -X main.commit=unknown -X main.date=1790933091"
        #40 0.724 go: go.mod requires go >= 1.26.0 (running go 1.25.14; GOTOOLCHAIN=local)
        #40 0.725 make: *** [Makefile:201: cli-linux-server] Error 1
        #40 ERROR: process "/bin/sh -c make VERSION=$VERSION COMMIT=$COMMIT cli-linux-server" did not complete successfully: exit code: 2
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringStartsWith('#40 0.724 go: go.mod requires go >= 1.26.0', $selected);
        $this->assertSame(
            'This project needs Go 1.26.0, but it was built with Go 1.25.14.',
            DeployFailureExplainer::explain($selected)
        );
    }

    public function test_a_real_git_failure_still_leads(): void
    {
        $this->assertStringStartsWith(
            'fatal: repository',
            FailureOutput::select("Cloning into 'x'...\nfatal: repository 'https://github.com/a/b/' not found")
        );
    }

    /** mydia's Flutter precache: the tar lines, not BuildKit's summary below them, name the cause. */
    public function test_an_owner_id_out_of_range_leads_the_region(): void
    {
        $output = <<<'OUT'
        #18 141.6 [2/11] Gradle Wrapper                                               46ms
        #18 141.7 /usr/bin/tar: gradlew: Cannot change ownership to uid 397546, gid 5000: Invalid argument
        #18 141.7 /usr/bin/tar: Exiting with failure status due to previous errors
        #18 141.7 Flutter could not download and/or extract https://storage.googleapis.com/gradle-wrapper.tgz. Ensure you have network connectivity.
        #18 141.7 The original exception was: ProcessException: The command failed with exit code 2
        #18 ERROR: process "/bin/sh -c flutter precache --web" did not complete successfully: exit code: 1
        ------
        failed to solve: process "/bin/sh -c flutter precache --web" did not complete successfully: exit code: 1
        OUT;

        $match = DeployFailureExplainer::match(FailureOutput::select($output));

        $this->assertSame('owner-id-out-of-range', $match['rule'] ?? null);
    }

    public function test_the_kernel_writing_npm_warnings_is_the_same_case(): void
    {
        $output = "npm warn deprecated a@1\nnpm warn deprecated b@2\nnpm error code 127\nnpm error path /app\n";

        $this->assertStringStartsWith('npm error code 127', FailureOutput::select($output));
    }

    /** BuildKit's own progress and webpack's per-module lines are the bulk. */
    public function test_progress_and_layer_headers_never_become_the_headline(): void
    {
        $output = <<<'OUT'
        #8 [stage-0 2/4] RUN npm install
        #8 0.123 <s> [webpack.Progress] 10% building 0/1 entries
        <s> [webpack.Progress] 40% building 100/200 modules
        ERROR  Failed to compile with 1 errors
        OUT;

        $this->assertStringStartsWith('ERROR  Failed to compile', FailureOutput::select($output));
    }

    /**
     * A failure no rule covers keeps the window of the last attempt (80 non-noise lines back), not a shorter tail, which
     * can cut away the only useful line (see the Composer case below).
     */
    public function test_an_unrecognised_failure_keeps_the_window_of_the_last_attempt(): void
    {
        $output = implode("\n", array_map(static fn (int $i): string => "harmless line {$i}", range(1, 200)))
            ."\nthe thing that actually broke\nand its detail";

        $selected = FailureOutput::select($output);

        $this->assertStringContainsString('the thing that actually broke', $selected);
        $this->assertStringNotContainsString('harmless line 1 ', $selected.' ', 'an earlier stage is not the failure');
        $this->assertStringNotContainsString('harmless line 100', $selected, 'an earlier stage is not the failure');
    }

    /**
     * Composer's platform failure (`Your requirements could not be resolved` / `Problem 1` / `- … requires ext-zstd …`)
     * matches no CAUSE pattern and is followed by a fixed boilerplate tail of ini paths and advice, so a short tail holds
     * no cause. Asserted through {@see DeployFailureExplainer}: what matters is whether the selection still explains it.
     */
    public function test_a_composer_platform_failure_still_explains_itself(): void
    {
        $output = <<<'OUT'
        Loading composer repositories with package information
        Updating dependencies
        Your requirements could not be resolved to an installable set of packages.

          Problem 1
            - root/app requires PHP extension ext-zstd * but it is missing from your system.

        To enable extensions, verify that they are enabled in your .ini files:
            - /usr/local/etc/php/conf.d/docker-php-ext-pcntl.ini
            - /usr/local/etc/php/conf.d/docker-php-ext-sodium.ini
            - /usr/local/etc/php/conf.d/docker-php-ext-zip.ini
        You can also run `php --ini` to show them.
        Alternatively, you can run Composer with `--ignore-platform-req=ext-zstd`.
        OUT;

        $explained = DeployFailureExplainer::match(FailureOutput::select($output));

        $this->assertSame('php-extension-missing', $explained['rule'] ?? null);
        $this->assertStringContainsString('zstd', $explained['message'] ?? '');
    }

    /**
     * BuildKit's `#N ERROR:` line is the cause, not progress noise: hitkeep's whole failure is that one line (an image tag
     * that does not exist), not the layer banner above it.
     */
    public function test_a_buildkit_error_line_leads(): void
    {
        $output = <<<'OUT'
        #5 [2/4] RUN go build ./...
        #5 CACHED
        #6 [3/4] FROM docker.io/library/golang:required-by-hk
        #6 ERROR: docker.io/library/golang:required-by-hk: not found
        ------
         > [3/4] FROM docker.io/library/golang:required-by-hk:
        ------
        failed to solve: docker.io/library/golang:required-by-hk: not found
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringStartsWith('#6 ERROR: docker.io/library/golang:required-by-hk: not found', $selected);
        // The layer banner is still dropped, and it is not the headline.
        $this->assertStringNotContainsString('[2/4] RUN go build', $selected);
    }

    /**
     * qdrant: rustc was killed compiling several crates, and the compile
     * errors were further above the memory failure than the region reaches.
     */
    public function test_a_step_that_ran_out_of_memory_leads_over_the_compile_errors_it_caused(): void
    {
        $lines = ['#22 177.7 error: could not compile `segment` (lib)'];
        for ($i = 0; $i < 20; $i++) {
            $lines[] = "#22 177.7 error: could not compile `crate{$i}` (lib)";
        }
        $lines[] = '#22 ERROR: process "/bin/sh -c cargo build --release" did not complete successfully: cannot allocate memory';
        $lines[] = '------';
        $lines[] = 'failed to solve: ResourceExhausted: process "/bin/sh -c cargo build --release" did not complete successfully: cannot allocate memory';

        $region = FailureOutput::select(implode("\n", $lines));

        $this->assertStringStartsWith('#22 ERROR: process', $region);
        $this->assertSame('out-of-memory', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * WolfStack (rust, host build): rustc was OOM-killed linking with `lto = "thin"`, and cargo's manifest warnings
     * pushed the host build container's own report past the region that `could not compile` starts.
     */
    public function test_a_host_build_oom_report_leads_over_the_compile_error_it_caused(): void
    {
        $lines = [
            'Compiling actix-multipart v0.7.2',
            'Compiling wolfstack v25.46.1 (/app)',
            'error: could not compile `wolfstack` (bin "wolfstack")',
            'Caused by:',
            "process didn't exit successfully: `rustc --crate-name wolfstack --edition=2024 src/main.rs -C opt-level=3 -C lto=thin -C codegen-units=1`",
        ];
        foreach (['actix-cors' => 105, 'lz4_flex' => 95, 'webpki-roots' => 48] as $crate => $line) {
            array_push(
                $lines,
                "warning: unused dependency `{$crate}`",
                "--> Cargo.toml:{$line}:1",
                '|',
                "{$line} | {$crate} = \"1\"",
                '| ^^^^^^^^^^^^^^^^^^',
                '|',
                "help: consider removing the dependency on `{$crate}`",
            );
        }
        $lines[] = 'warning: `wolfstack` (manifest) generated 3 warnings';
        $lines[] = DindHostBuilder::OOM_REPORT;

        $output = implode("\n", $lines);
        $region = FailureOutput::select($output);

        $this->assertStringStartsWith(DindHostBuilder::OOM_REPORT, $region);
        $match = DeployFailureExplainer::match($region);
        $this->assertSame('out-of-memory', $match['rule'] ?? null);
        $this->assertStringContainsString("engine's build container", $match['message'] ?? '');
    }

    /** The sentence HostCompile names an OOM-killed host build with leads too, though the compile error follows it. */
    public function test_the_host_compile_oom_sentence_leads_over_the_compile_error_below_it(): void
    {
        $output = 'The host build container ran out of memory at its limit of 8192 MB and the kernel killed the build. '
            ."That limit is set for the server (DEPLOY_BUILD_MEMORY), not by the project's memory limit.\n"
            ."error: could not compile `wolfstack` (bin \"wolfstack\")\n"
            ."Caused by:\n"
            ."process didn't exit successfully: `rustc --crate-name wolfstack src/main.rs` (signal: 9, SIGKILL: kill)";

        $this->assertSame('out-of-memory', DeployFailureExplainer::match(FailureOutput::select($output))['rule'] ?? null);
    }

    /**
     * The whole server ran out while a host build was below its own limit: the broker's report
     * and HostCompile's sentence lead the region like an OOM at the limit, and name the server, not the build container.
     */
    public function test_a_server_oom_report_leads_and_names_the_server(): void
    {
        foreach ([
            "> next build\nCollecting page data using 11 workers ...\nKilled\n".DindHostBuilder::SERVER_OOM_REPORT,
            'The server ran out of memory during the host build, and the kernel killed the build while its container was '
                ."below its limit of 8192 MB.\nerror: could not compile `wolfstack` (bin \"wolfstack\")\nCaused by:\n"
                ."process didn't exit successfully: `rustc --crate-name wolfstack src/main.rs` (signal: 9, SIGKILL: kill)",
        ] as $output) {
            $match = DeployFailureExplainer::match(FailureOutput::select($output));

            $this->assertSame('server-out-of-memory', $match['rule'] ?? null, $output);
            $this->assertStringContainsString('The server ran out of memory', $match['message'] ?? '');
        }
    }

    /** A compile error with no OOM report is still the project's code. */
    public function test_a_compile_error_without_an_oom_report_stays_a_compile_error(): void
    {
        $output = "Compiling dinotty-server v0.31.1 (/app)\n"
            ."error[E0599]: no associated function or constant named `get` found for struct `StaticFiles` in the current scope\n"
            ."error: could not compile `dinotty-server` (bin \"dinotty-server\") due to 7 previous errors";

        $this->assertSame('rust-compile-failed', DeployFailureExplainer::match(FailureOutput::select($output))['rule'] ?? null);
    }

    /**
     * The daemon refusing to create a container -- akkoma's shape, where the
     * app's own image builds and sysbox will not run it.
     */
    public function test_a_daemon_refusal_leads(): void
    {
        $output = <<<'OUT'
        #6 6.920 (129/159) Installing perl-error (0.17029-r1)
        Error response from daemon: failed to create task for container: failed to create shim task: OCI runtime create failed: runc create failed: unable to start container process
        OUT;

        $this->assertStringStartsWith('Error response from daemon:', FailureOutput::select($output));
    }

    /**
     * Docker compose's own logfmt notices (`level=warning msg="The \"IMAGE\" variable is not set..."`) are not the
     * failure; the line beneath says why:
     *
     *   foodsoft  -> service "foodsoft" has neither an image nor a build
     *                context specified: invalid compose project
     *   coreshop  -> failed to pull OCI resource "...": ... 401 Unauthorized
     *   assets    -> unable to get image 'ghcr.io/venil7/assets:': Error
     *                response from daemon: invalid reference format
     */
    public function test_a_compose_notice_does_not_lead(): void
    {
        $output = <<<'OUT'
        time="2026-09-14T17:51:21Z" level=warning msg="The \"IMAGE\" variable is not set. Defaulting to a blank string."
        time="2026-09-14T17:51:21Z" level=warning msg="The \"DOMAIN\" variable is not set. Defaulting to a blank string."
        service "foodsoft" has neither an image nor a build context specified: invalid compose project
        OUT;

        $this->assertStringStartsWith(
            'service "foodsoft" has neither an image nor a build context specified',
            FailureOutput::select($output)
        );
    }

    /** `level=info` is a notice too -- coreshop's first line is one. */
    public function test_a_compose_info_line_does_not_lead_either(): void
    {
        $output = <<<'OUT'
        time="2026-09-14T17:50:07Z" level=info msg="fetch failed" error="failed to authorize: ... 401 Unauthorized" host=ghcr.io
        failed to pull OCI resource "ghcr.io/cors-gmbh/dev-compose:pimcore2026.1": failed to authorize: failed to fetch anonymous token: unexpected status ... 401 Unauthorized
        OUT;

        $this->assertStringStartsWith('failed to pull OCI resource', FailureOutput::select($output));
    }

    /**
     * ...but `level=error` is compose saying something went wrong, so it is
     * kept: dropping every logfmt line would throw away the real ones.
     */
    public function test_a_compose_error_line_is_kept(): void
    {
        $output = 'time="2026-09-14T17:00:00Z" level=error msg="dependency failed to start: container is unhealthy"';

        $this->assertStringContainsString('dependency failed to start', FailureOutput::select($output));
    }

    /** An image the daemon refuses to fetch, in compose's own words. */
    public function test_an_unfetchable_image_leads(): void
    {
        $output = <<<'OUT'
        time="2026-09-14T17:49:06Z" level=warning msg="The \"ASSETS_CACHE_TTL\" variable is not set."
        unable to get image 'ghcr.io/venil7/assets:': Error response from daemon: invalid reference format
        OUT;

        $this->assertStringStartsWith("unable to get image 'ghcr.io/venil7/assets:'", FailureOutput::select($output));
    }

    /**
     * The `maven:` image's entrypoint cannot create its directories under HOME=/root when the engine compiles Java on the
     * host as the account, and says so before Maven's real `[ERROR] Failed to execute goal ...` (openmeetings). The
     * selector agrees with {@see DeployFailureExplainer}, which treats the same line as a decoy.
     */
    public function test_a_maven_entrypoint_mkdir_does_not_lead_past_the_goal_failure(): void
    {
        $output = <<<'OUT'
        Compiling application on host
        Waiting for the host build slot
        Can not write to /root/.m2/copy_reference_file.log. Wrong volume permissions? Carrying on ...
        mkdir: cannot create directory ‘/root’: Permission denied
        Picked up JAVA_TOOL_OPTIONS: -Xmx3642m
        [INFO] Scanning for projects...
        [INFO] Downloading from central: https://repo.maven.apache.org/maven2/org/apache/apache/39/apache-39.pom
        [INFO] BUILD FAILURE
        [ERROR] Failed to execute goal org.apache.rat:apache-rat-plugin:0.18:check (default) on project openmeetings-parent: Counter(s) UNAPPROVED exceeded minimum or maximum values.
        [ERROR] To see the full stack trace of the errors, re-run Maven with the -e switch.
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringStartsWith(
            '[ERROR] Failed to execute goal org.apache.rat:apache-rat-plugin:0.18:check',
            $selected,
            'the goal line names whose failure this is'
        );
        $this->assertStringNotContainsString('mkdir: cannot create directory', $selected);
        // Maven's per-module chatter is not the headline either.
        $this->assertStringNotContainsString('[INFO] Scanning for projects', $selected);
    }

    /**
     * The `maven:*-eclipse-temurin-*` images print the same decoy without a path.
     */
    public function test_the_temurin_maven_entrypoint_decoy_does_not_lead_either(): void
    {
        $output = <<<'OUT'
        Compiling application on host
        mkdir: Permission denied
        Can not write to /root/.m2/copy_reference_file.log. Wrong volume permissions? Carrying on ...
        Picked up JAVA_TOOL_OPTIONS: -Xmx1433m
        [INFO] Scanning for projects...
        [ERROR] Failed to execute goal on project chronos: Could not collect dependencies for project org.apache.mesos:chronos:jar:3.0.3-SNAPSHOT
        [ERROR] -> [Help 1]
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringStartsWith('[ERROR] Failed to execute goal on project chronos', $selected);
        $this->assertStringNotContainsString('mkdir: Permission denied', $selected);
        $this->assertStringNotContainsString('Can not write to', $selected);
    }

    public function test_a_stderr_of_only_the_entrypoint_decoy_gives_way_to_mavens_failure(): void
    {
        $stderr = "mkdir: Permission denied\nCan not write to /root/.m2/copy_reference_file.log. Wrong volume permissions? Carrying on ...\nPicked up JAVA_TOOL_OPTIONS: -Xmx1433m\n";
        $stdout = "[INFO] BUILD FAILURE\n[ERROR] Failed to execute goal org.apache.maven.plugins:maven-compiler-plugin:3.13.0:compile (default-compile) on project questdb: Compilation failure\n";

        $reason = FailureOutput::fromStreams($stderr, $stdout);

        $this->assertStringContainsString('[ERROR] Failed to execute goal org.apache.maven.plugins:maven-compiler-plugin', $reason);
        $this->assertStringNotContainsString('mkdir: Permission denied', $reason);
    }

    /**
     * ...but a `mkdir` that names anything else is still a finding. Only the
     * maven image's own path is dropped.
     */
    public function test_a_mkdir_that_is_not_the_maven_entrypoint_still_leads(): void
    {
        $output = <<<'OUT'
        [INFO] Scanning for projects...
        mkdir: cannot create directory ‘/app/storage/framework/views’: Permission denied
        OUT;

        $this->assertStringStartsWith(
            'mkdir: cannot create directory ‘/app/storage',
            FailureOutput::select($output)
        );
    }

    /**
     * A Go host compile runs as the account, so `apk add git` prints `ERROR: Unable to open log: Permission denied` and is
     * ignored ({@see GoRuntime::buildCommand()} wraps it in `|| true`); the real failure is the line beneath it.
     */
    public function test_the_host_builds_own_log_error_does_not_lead(): void
    {
        $output = <<<'OUT'
        Loaded base image golang:1.25-alpine from host cache
        Compiling application on host
        ERROR: Unable to open log: Permission denied
        package github.com/stashapp/stash: build constraints exclude all Go files in /app
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringStartsWith('package github.com/stashapp/stash', $selected);
        $this->assertStringNotContainsString('Unable to open log', $selected);
    }

    /** ...but an `ERROR:` with a different subject is still a finding. */
    public function test_an_error_with_another_subject_is_kept(): void
    {
        $output = 'ERROR: Unable to open /srv/app/config.yml: No such file or directory';

        $this->assertStringStartsWith('ERROR: Unable to open /srv/app', FailureOutput::select($output));
    }

    public function test_empty_and_all_noise_answer_nothing(): void
    {
        $this->assertSame('', FailureOutput::select(''));
        $this->assertSame('', FailureOutput::select("npm warn deprecated a@1\n\n   \n"));
    }

    /**
     * AppLauncher's shape: the failed step's `#N` lines, then compose's stderr.
     * `Image ... Building` is noise, so without this the region kept the pull
     * error and lost the proof the tag is built here.
     */
    public function test_the_pull_of_a_tag_compose_builds_is_not_the_reason(): void
    {
        $output = <<<'OUT'
#6 [2/2] RUN echo "gex296 local build step" && exit 1
#6 0.421 gex296 local build step
#6 ERROR: process "/bin/sh -c echo \"gex296 local build step\" && exit 1" did not complete successfully: exit code: 1
 Image probe-local:latest Pulling 
 Image probe-local:latest Error failed to resolve reference "docker.io/library/probe-local:latest": docker.io/library/probe-local:latest: not found
 Image probe-local:latest Building 
failed to solve: process "/bin/sh -c echo \"gex296 local build step\" && exit 1" did not complete successfully: exit code: 1
OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringNotContainsString('failed to resolve reference', $selected);
        $this->assertSame('build-step-failed', DeployFailureExplainer::match($selected)['rule'] ?? null);
    }

    public function test_the_pull_error_of_a_tag_nothing_builds_is_kept(): void
    {
        $output = <<<'OUT'
 Image other/app:1 Error failed to resolve reference "docker.io/other/app:1": docker.io/other/app:1: not found
 Image probe-local:latest Building 
OUT;

        $this->assertStringContainsString('other/app:1 Error failed to resolve', FailureOutput::select($output));
    }

    /**
     * `docker compose up -d` on a stack whose datastore never turned healthy,
     * captured from Compose on Docker 29.8.1 and trimmed (rero-ils): the one
     * line that says why sits below the layer downloads.
     */
    public const COMPOSE_UNHEALTHY_DEPENDENCY = <<<'OUT'
         Image postgres:17-alpine Pulling 
         Image curlimages/curl Pulling 
         Image redis:alpine Pulling 
         8c9c3a906635 Pulling fs layer 0B
         618072543738 Pulling fs layer 0B
         d0c1d894c237 Pulling fs layer 0B
         2f1039339059 Pulling fs layer 0B
         095940d4ebca Pulling fs layer 0B
         d60026184d2e Pulling fs layer 0B
         4f4fb700ef54 Pulling fs layer 0B
         b18ba029a163 Pulling fs layer 0B
         4ece9a32c307 Pulling fs layer 0B
         a8a481ae6efc Pulling fs layer 0B
         eb805f20f060 Pulling fs layer 0B
         f3b07e8a357c Pulling fs layer 0B
         7ccdb0dcae74 Pulling fs layer 0B
         43f9814c9a3b Pulling fs layer 0B
         93a3470d5852 Pulling fs layer 0B
         3333950675b2 Pulling fs layer 0B
         b0a0d9d2abf2 Pulling fs layer 0B
         e2de96513ba9 Pulling fs layer 0B
         4f4fb700ef54 Download complete 0B
         8c9c3a906635 Downloading 1.049MB
         2f1039339059 Download complete 0B
         Image curlimages/curl Pulled 
         Image redis:alpine Pulled 
         Image postgres:17-alpine Pulled 
         Network r_default Creating 
         Network r_default Created 
         Network r_default Created 
         Container r-cache-1 Creating 
         Container r-db-1 Creating 
         Container r-cache-1 Created 
         Container r-db-1 Created 
         Container r-init-1 Creating 
         Container r-init-1 Created 
         Container r-cache-1 Starting 
         Container r-db-1 Starting 
         Container r-cache-1 Started 
         Container r-db-1 Started 
         Container r-db-1 Waiting 
         Container r-db-1 Error dependency db failed to start
        dependency failed to start: container r-db-1 is unhealthy
        OUT;

    public function test_compose_progress_is_not_the_reason(): void
    {
        $selected = FailureOutput::select(self::COMPOSE_UNHEALTHY_DEPENDENCY);

        $this->assertStringStartsWith('dependency failed to start: container r-db-1 is unhealthy', $selected);
        $this->assertStringNotContainsString('Downloading', $selected);
        $this->assertStringNotContainsString('Pulling', $selected);
    }

    public function test_a_compose_line_that_says_error_is_kept(): void
    {
        $output = <<<'OUT'
         Image HaschekSolutions/pictshare:3 Pulling 
         Image HaschekSolutions/pictshare:3 Error failed to resolve reference "HaschekSolutions/pictshare:3": no such host
         Container project-mongo-1 Error dependency mongo failed to start
        OUT;

        $selected = FailureOutput::select($output);

        $this->assertStringContainsString('Image HaschekSolutions/pictshare:3 Error failed to resolve', $selected);
        $this->assertStringContainsString('Container project-mongo-1 Error dependency', $selected);
        $this->assertStringNotContainsString('Pulling', $selected);
    }

    /**
     * tigase-server: the host compile's stderr is only the maven image's mkdir
     * and the JVM banner, and Maven's own failure is on stdout. The deploy said
     * "Failed to start app: mkdir: cannot create directory '/root'".
     */
    private const TYPEHERO_STDOUT = <<<'OUT'
        node_modules installed, building
        • Packages in scope: @repo/auth, @repo/db, @repo/lint, @repo/monaco, @repo/og-utils, @repo/tsconfig, @repo/ui, web
        • Running build in 8 packages
        • Remote caching disabled
        @repo/db:db:generate: cache miss, executing 8ac8c08078b3ed92
        @repo/db:db:generate:
        @repo/db:db:generate: > @repo/db@0.1.1 db:generate /app/packages/db
        @repo/db:db:generate: > dotenv -e ../../.env prisma generate
        @repo/db:db:generate:
        @repo/db:db:generate: prisma:warn Prisma failed to detect the libssl/openssl version to use, and may not work as expected. Defaulting to "openssl-1.1.x".
        @repo/db:db:generate: Please manually install OpenSSL via `apt-get update -y && apt-get install -y openssl` and try installing Prisma again. If you're running Prisma on Docker, add this command to your Dockerfile, or switch to an image that already has OpenSSL installed.
        @repo/db:db:generate: Prisma schema loaded from schema.prisma
        @repo/db:db:generate: prisma:warn Prisma failed to detect the libssl/openssl version to use, and may not work as expected. Defaulting to "openssl-1.1.x".
        @repo/db:db:generate: Please manually install OpenSSL via `apt-get update -y && apt-get install -y openssl` and try installing Prisma again. If you're running Prisma on Docker, add this command to your Dockerfile, or switch to an image that already has OpenSSL installed.
        @repo/db:db:generate:
        @repo/db:db:generate: ✔ Generated Prisma Client (v5.21.1) to ./../../node_modules/@prisma/client in 372ms
        @repo/db:db:generate:
        @repo/db:db:generate: Start by importing your Prisma Client (See: http://pris.ly/d/importing-client)
        @repo/db:db:generate:
        @repo/db:db:generate: Tip: Want to turn off tips and other hints? https://pris.ly/tip-4-nohints
        @repo/db:db:generate:
        web:build: cache miss, executing 322b7858c07c5672
        web:build:
        web:build: > web@0.1.0 build /app/apps/web
        web:build: > dotenv -e ../../.env next build
        web:build:
        web:build: ⚠ No build cache found. Please configure build caching for faster rebuilds. Read more: https://nextjs.org/docs/messages/no-cache
        web:build: ▲ Next.js 16.2.10 (Turbopack)
        web:build: - Experiments (use with caution):
        web:build:   · clientTraceMetadata
        web:build:
        web:build:   Creating an optimized production build ...
        web:build: Browserslist: browsers data (caniuse-lite) is 19 months old. Please run:
        web:build:   npx update-browserslist-db@latest
        web:build:   Why you should do it regularly: https://github.com/browserslist/update-db#readme
        web:build: Turbopack build encountered 1 warnings:
        web:build: [externals]/@prisma/client
        web:build: unexpected export *
        web:build: export * used with module [externals]/@prisma/client [external] (@prisma/client, cjs, [project]/node_modules/@prisma/client) which is a CommonJS module with exports only available at runtime
        web:build: List all export names manually (`export { a, b, c } from "...") or rewrite the module to ESM, to avoid the additional runtime code.`
        web:build:
        web:build: Import trace:
        web:build:   external:
        web:build:     [externals]/@prisma/client [external]
        web:build:     ./apps/web/src/app/api/cron/sync-contributors/route.ts [App Route]
        web:build:
        web:build: ✓ Compiled successfully in 26.9s
        web:build:   Running next.config.js provided runAfterProductionCompile ...
        web:build: ✓ Completed runAfterProductionCompile in 776ms
        web:build:   Running TypeScript ...
        web:build:   Finished TypeScript in 24.3s ...
        web:build:   Collecting page data using 7 workers ...
        web:build: Error: No GITHUB_ID has been provided.
        web:build:     at module evaluation (.next/server/chunks/_0kwpera._.js:405:63055)
        web:build:     at instantiateModule (.next/server/chunks/[turbopack]_runtime.js:853:9)
        web:build:     at getOrInstantiateModuleFromParent (.next/server/chunks/[turbopack]_runtime.js:877:12)
        web:build:     at Context.esmImport [as i] (.next/server/chunks/[turbopack]_runtime.js:281:20)
        web:build:     at module evaluation (.next/server/chunks/[root-of-the-server]__0fsw-9c._.js:2:1642)
        web:build:     at instantiateModule (.next/server/chunks/[turbopack]_runtime.js:853:9)
        web:build:     at instantiateRuntimeModule (.next/server/chunks/[turbopack]_runtime.js:882:12)
        web:build:     at getOrInstantiateRuntimeModule (.next/server/chunks/[turbopack]_runtime.js:895:12)
        web:build:     at Object.m (.next/server/chunks/[turbopack]_runtime.js:898:18)
        web:build:     at Object.<anonymous> (.next/server/app/api/auth/[...nextauth]/route.js:7:3)
        web:build:
        web:build: > Build error occurred
        web:build: Error: Failed to collect page data for /api/auth/[...nextauth]
        web:build:     at ignore-listed frames {
        web:build:   type: 'Error'
        web:build: }
        web:build:  ELIFECYCLE  Command failed with exit code 1.
        Tasks:    1 successful, 2 total
        Cached:    0 cached, 2 total
        Time:    1m3.701s
        Failed:    web#build
        OUT;

    private const TYPEHERO_STDERR = <<<'OUT'
        Attention:
        Turborepo now collects completely anonymous telemetry regarding usage.
        This information is used to shape the Turborepo roadmap and prioritize features.
        You can learn more, including how to opt-out if you'd not like to participate in this anonymous program, by visiting the following URL:
        https://turborepo.com/docs/telemetry
        web:build: ERROR: command finished with error: command (/app/apps/web) /tmp/corepack-bin/pnpm run build exited (1)
        web#build: command (/app/apps/web) /tmp/corepack-bin/pnpm run build exited (1)
         ERROR  run failed: command  exited (1)
        OUT;

    private const TIGASE_STDERR = "mkdir: cannot create directory ‘/root’: Permission denied\nPicked up JAVA_TOOL_OPTIONS: -Xmx3641m\n";

    private const TIGASE_STDOUT = <<<'OUT'
        [INFO] Compiling 816 source files with javac [debug release 25] to target/classes
        [INFO] ------------------------------------------------------------------------
        [INFO] BUILD FAILURE
        [INFO] ------------------------------------------------------------------------
        [INFO] Total time:  36.629 s
        [INFO] --             Maven Build Time Profiler Summary                      --
        [INFO]         1189 ms : compile
        [INFO] 99,363 ms  54,170,013 bytes. 0.52 MiB / s
        [INFO] ForkTime: 0
        [ERROR] Failed to execute goal org.apache.maven.plugins:maven-compiler-plugin:3.15.0:compile (default-compile) on project tigase-server: Fatal error compiling: error: release version 25 not supported -> [Help 1]
        [ERROR]
        [ERROR] To see the full stack trace of the errors, re-run Maven with the -e switch.
        [ERROR] Re-run Maven using the -X switch to enable full debug logging.
        OUT;

    public function test_the_maven_entrypoint_mkdir_is_noise_with_the_quotes_coreutils_prints(): void
    {
        $this->assertSame('', FailureOutput::select(self::TIGASE_STDERR));
        $this->assertSame('', FailureOutput::select("mkdir: cannot create directory '/root': Permission denied"));
    }

    public function test_a_noise_only_stderr_hands_over_to_the_failure_on_stdout(): void
    {
        $text = FailureOutput::fromStreams(self::TIGASE_STDERR, self::TIGASE_STDOUT);

        $this->assertStringStartsWith('[ERROR] Failed to execute goal org.apache.maven.plugins:maven-compiler-plugin', $text);
        $this->assertStringNotContainsString('mkdir', $text);
        $this->assertStringContainsString('Java 25', (string) DeployFailureExplainer::explain($text));
    }

    public function test_a_stderr_that_says_something_is_kept(): void
    {
        $stderr = "npm error code ERESOLVE\nnpm error ERESOLVE unable to resolve dependency tree\n";

        $this->assertSame($stderr, FailureOutput::fromStreams($stderr, "added 12 packages\n"));
        $this->assertSame('only stdout', FailureOutput::fromStreams('', 'only stdout'));
    }

    /**
     * technomancy-dev/00 on a Debian 11 base: apt says why above `#8 ERROR:`, and
     * the region started at that line, so the deploy read "A build step failed".
     * Real streams of `docker compose up --build`, joined as AppLauncher does.
     */
    public function test_apts_own_error_lines_lead_a_failed_package_install(): void
    {
        $stdout = "#8 3.263 Get:9 http://deb.debian.org/debian bullseye/main amd64 libncurses5 amd64 6.2+20201114-2+deb11u2 [96.8 kB]\n"
            ."#8 3.264 Get:10 http://deb.debian.org/debian bullseye/main amd64 pandoc-data all 2.9.2.1-1+deb11u1 [377 kB]\n"
            ."#8 3.278 Get:11 http://deb.debian.org/debian bullseye/main amd64 pandoc amd64 2.9.2.1-1+deb11u1 [18.5 MB]\n"
            ."#8 3.445 Fetched 19.5 MB in 0s (81.8 MB/s)\n"
            .'#8 3.445 E: Failed to fetch http://deb.debian.org/debian-security/pool/updates/main/o/openssl/openssl_1.1.1w-0%2bdeb11u8_amd64.deb  404  Not Found [IP: '.TestNetwork::public(132)." 80]\n"
            .'#8 3.445 E: Failed to fetch http://deb.debian.org/debian-security/pool/updates/main/c/ca-certificates/ca-certificates_20250419%7edeb12u1%7edeb11u1_all.deb  404  Not Found [IP: '.TestNetwork::public(132)." 80]\n"
            .'#8 3.445 E: Failed to fetch http://deb.debian.org/debian-security/pool/updates/main/g/glibc/libc-l10n_2.31-13%2bdeb11u14_all.deb  404  Not Found [IP: '.TestNetwork::public(132)." 80]\n"
            .'#8 3.445 E: Failed to fetch http://deb.debian.org/debian-security/pool/updates/main/g/glibc/locales_2.31-13%2bdeb11u14_all.deb  404  Not Found [IP: '.TestNetwork::public(132)." 80]\n"
            ."#8 3.445 E: Unable to fetch some archives, maybe run apt-get update or try with --fix-missing?\n"
            ."#8 ERROR: process \"/bin/sh -c apt-get update -y &&     apt-get install -y libstdc++6 openssl libncurses5 locales ca-certificates pandoc     && apt-get clean && rm -f /var/lib/apt/lists/*_*\" did not complete successfully: exit code: 100\n";
        $stderr = " Image project-app Building \n"
            ."Dockerfile:77\n"
            ."\n"
            ."--------------------\n"
            ."\n"
            ."  76 |     \n"
            ."\n"
            ."  77 | >>> RUN apt-get update -y && \\\n"
            ."\n"
            ."  78 | >>>     apt-get install -y libstdc++6 openssl libncurses5 locales ca-certificates pandoc \\\n"
            ."\n"
            ."  79 | >>>     && apt-get clean && rm -f /var/lib/apt/lists/*_*\n"
            ."\n"
            ."  80 |     \n"
            ."\n"
            ."--------------------\n"
            ."\n"
            ."failed to solve: process \"/bin/sh -c apt-get update -y &&     apt-get install -y libstdc++6 openssl libncurses5 locales ca-certificates pandoc     && apt-get clean && rm -f /var/lib/apt/lists/*_*\" did not complete successfully: exit code: 100\n"
            ."\n";
        $raw = FailureOutput::failedBuildStep($stdout)."\n".$stderr;

        $region = FailureOutput::select($raw);

        $this->assertStringStartsWith('#8 3.445 E: Failed to fetch', $region);
        $this->assertSame('package-archive-gone', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /** Nault on node:16: apt-get update stops at Debian 10's missing Release files, the 404s above them out of the region. */
    public function test_a_release_moved_to_the_archive_is_named_through_the_real_chain(): void
    {
        $stdout = "#10 [build 3/7] RUN apt-get update && apt-get install -y   libudev-dev   libusb-1.0-0-dev\n"
            ."#10 0.557 Err:4 http://deb.debian.org/debian buster Release\n"
            .'#10 0.557   404  Not Found [IP: '.TestNetwork::public(132)." 80]\n"
            ."#10 0.563 Err:5 http://deb.debian.org/debian-security buster/updates Release\n"
            .'#10 0.563   404  Not Found [IP: '.TestNetwork::public(132)." 80]\n"
            ."#10 0.573 Reading package lists...\n"
            ."#10 0.583 E: The repository 'http://deb.debian.org/debian buster Release' does not have a Release file.\n"
            ."#10 0.583 E: The repository 'http://deb.debian.org/debian-security buster/updates Release' does not have a Release file.\n"
            ."#10 0.583 E: The repository 'http://deb.debian.org/debian buster-updates Release' does not have a Release file.\n"
            ."#10 ERROR: process \"/bin/sh -c apt-get update && apt-get install -y   libudev-dev   libusb-1.0-0-dev\" did not complete successfully: exit code: 100\n";
        $stderr = "Dockerfile:4\n"
            ."--------------------\n"
            ."   3 |     WORKDIR /usr/src/app\n"
            ."   4 | >>> RUN apt-get update && apt-get install -y \\\n"
            ."--------------------\n"
            ."failed to solve: process \"/bin/sh -c apt-get update && apt-get install -y   libudev-dev   libusb-1.0-0-dev\" did not complete successfully: exit code: 100\n";
        $raw = FailureOutput::failedBuildStep($stdout)."\n".$stderr;

        $region = FailureOutput::select($raw);
        $match = DeployFailureExplainer::match($region);

        $this->assertStringStartsWith("#10 0.583 E: The repository 'http://deb.debian.org/debian buster Release'", $region);
        $this->assertSame('package-archive-gone', $match['rule'] ?? null);
        $this->assertStringContainsString('Debian 10 (buster)', $match['message'] ?? '');
    }

    public function test_a_bare_apt_error_leads(): void
    {
        $this->assertStringStartsWith(
            'E: Unable to locate package libfoo-dev',
            FailureOutput::select("Reading package lists...\nE: Unable to locate package libfoo-dev\nexit code: 100")
        );
    }

    /** Rust's best-effort `apt-get update` as the account, wrapped in `|| true`. */
    public function test_apt_lists_permission_line_is_noise(): void
    {
        $this->assertSame('', FailureOutput::select(
            'E: List directory /var/lib/apt/lists/partial is missing. - Acquire (13: Permission denied)'
        ));
    }

    /** OpenSourcePOS's host frontend build: stderr of `docker run node:22-bookworm`, gulp failing. */
    private const HOST_BUILD_PULL_STDERR = <<<'ERR'
        Unable to find image 'node:22-bookworm' locally
        22-bookworm: Pulling from library/node
        0c06829c34ad: Pulling fs layer
        105754cf457c: Pulling fs layer
        0c06829c34ad: Download complete
        105754cf457c: Pull complete
        Digest: sha256:363e1587494626837fa7f9a23bdb453d13b0ff3c67c705c2805cfc69c2d2fad7
        Status: Downloaded newer image for node:22-bookworm
        npm warn deprecated gulp-util@3.0.8: gulp-util is deprecated
        [18:02:31] 'update-licenses' errored after 24 ms
        [18:02:31] Error: Command `composer licenses --format=json --no-dev > public/license/composer.LICENSES` exited with code 127
            at ChildProcess.handleSubShellExit (/app/node_modules/gulp-run/command.js:166:13)
        [18:02:31] 'default' errored after 38 ms
        ERR;

    /**
     * electerm-web's out-of-sync lockfile on npm 11: the usage text after EUSAGE
     * is longer than WINDOW, so the region began mid-usage and the deploy quoted
     * it. Real stderr of the host build.
     */
    public function test_an_npm_error_block_longer_than_the_window_leads_from_its_start(): void
    {
        $stderr = <<<'NPMUSAGE'
Unable to find image 'node:24-bookworm' locally
24-bookworm: Pulling from library/node
4cc81be23c06: Pulling fs layer
240de4f9ec20: Pulling fs layer
496e07b192ff: Pulling fs layer
7f25c0042239: Pulling fs layer
26d180362d43: Download complete
4cc81be23c06: Download complete
f133ed9f16b1: Download complete
496e07b192ff: Download complete
7f25c0042239: Download complete
7f25c0042239: Pull complete
240de4f9ec20: Download complete
240de4f9ec20: Pull complete
4cc81be23c06: Pull complete
496e07b192ff: Pull complete
Digest: sha256:64af3819f9275802414d7cdc38c27e9d82bd564dec4d4da87d008255d36c63b4
Status: Downloaded newer image for node:24-bookworm
npm error code EUSAGE
npm error
npm error `npm ci` can only install packages when your package.json and package-lock.json or npm-shrinkwrap.json are in sync. Please update your lock file with `npm install` before continuing.
npm error
npm error Missing: @types/react@19.3.0 from lock file
npm error
npm error Clean install a project
npm error
npm error Usage:
npm error npm ci
npm error
npm error Options:
npm error [--install-strategy <hoisted|nested|shallow|linked>] [--legacy-bundling]
npm error [--global-style] [--omit <dev|optional|peer> [--omit <dev|optional|peer> ...]]
npm error [--include <prod|dev|optional|peer> [--include <prod|dev|optional|peer> ...]]
npm error [--strict-peer-deps] [--foreground-scripts] [--ignore-scripts]
npm error [--allow-directory <all|none|root>] [--allow-file <all|none|root>]
npm error [--allow-git <all|none|root>] [--allow-remote <all|none|root>]
npm error [--allow-scripts <package-list> [--allow-scripts <package-list> ...]]
npm error [--strict-allow-scripts] [--dangerously-allow-all-scripts] [--no-audit]
npm error [--no-bin-links] [--no-fund] [--dry-run]
npm error [-w|--workspace <workspace-name> [-w|--workspace <workspace-name> ...]]
npm error [--workspaces] [--include-workspace-root] [--install-links]
npm error
npm error   --install-strategy
npm error     Sets the strategy for installing packages in node_modules.
npm error
npm error   --legacy-bundling
npm error     Instead of hoisting package installs in `node_modules`, install packages
npm error
npm error   --global-style
npm error     Only install direct dependencies in the top level `node_modules`,
npm error
npm error   --omit
npm error     Dependency types to omit from the installation tree on disk.
npm error
npm error   --include
npm error     Option that allows for defining which types of dependencies to install.
npm error
npm error   --strict-peer-deps
npm error     If set to `true`, and `--legacy-peer-deps` is not set, then _any_
npm error
npm error   --foreground-scripts
npm error     Run all build scripts (ie, `preinstall`, `install`, and
npm error
npm error   --ignore-scripts
npm error     If true, npm does not run scripts specified in package.json files.
npm error
npm error   --allow-directory
npm error     Limits the ability for npm to install dependencies from directories.
npm error
npm error   --allow-file
npm error     Limits the ability for npm to install dependencies from tarball files.
npm error
npm error   --allow-git
npm error     Limits the ability for npm to fetch dependencies from git references.
npm error
npm error   --allow-remote
npm error     Limits the ability for npm to fetch dependencies from urls.
npm error
npm error   --allow-scripts
npm error     Comma-separated list of packages whose install-time lifecycle scripts
npm error
npm error   --strict-allow-scripts
npm error     If `true`, turn the install-script policy from a warning into a hard
npm error
npm error   --dangerously-allow-all-scripts
npm error     If `true`, bypass the `allowScripts` policy entirely and run every
npm error
npm error   --audit
npm error     When "true" submit audit reports alongside the current npm command to the
npm error
npm error   --bin-links
npm error     Tells npm to create symlinks (or `.cmd` shims on Windows) for package
npm error
npm error   --fund
npm error     When "true" displays the message at the end of each `npm install`
npm error
npm error   --dry-run
npm error     Indicates that you don't want npm to make any changes and that it should
npm error
npm error   -w|--workspace
npm error     Enable running a command in the context of the configured workspaces of the
npm error
npm error   --workspaces
npm error     Set to true to run the command in the context of **all** configured
npm error
npm error   --include-workspace-root
npm error     Include the workspace root when workspaces are enabled for a command.
npm error
npm error   --install-links
npm error     When set file: protocol dependencies will be packed and installed as
npm error
npm error aliases: clean-install, ic, install-clean, isntall-clean
npm error
npm error Run "npm help ci" for more info
npm error A complete log of this run can be found in: /var/cache/pa-js/npm/_logs/2026-10-02T08_57_27_453Z-debug-0.log
NPMUSAGE;

        $region = FailureOutput::select($stderr);

        $this->assertStringStartsWith('npm error code EUSAGE', $region);
        $match = DeployFailureExplainer::match($region);
        $this->assertSame('npm-lockfile-out-of-sync', $match['rule'] ?? null);
        $this->assertStringContainsString('(npm: Missing: @types/react@19.3.0 from lock file)', $match['message']);
    }

    public function test_an_npm_error_block_inside_the_window_is_unchanged(): void
    {
        $output = "> build\nnpm error code ELIFECYCLE\nnpm error errno 1\nnpm error app@1.0.0 build: `vite build`";

        $this->assertStringStartsWith('npm error code ELIFECYCLE', FailureOutput::select($output));
    }

    public function test_docker_runs_image_pull_is_not_the_reason(): void
    {
        $region = FailureOutput::select(self::HOST_BUILD_PULL_STDERR);

        $this->assertStringStartsWith("[18:02:31] 'update-licenses' errored", $region);
        $this->assertStringNotContainsString('Pulling', $region);
        $this->assertStringNotContainsString('Digest:', $region);
    }

    public function test_an_unexplained_host_build_failure_leads_with_what_the_build_said(): void
    {
        $text = FailureOutput::withoutNoise(FailureOutput::fromStreams(self::HOST_BUILD_PULL_STDERR, "added 574 packages\n"));

        $this->assertStringStartsWith("[18:02:31] 'update-licenses' errored", $text);
        $this->assertStringContainsString('exited with code 127', $text);
        $this->assertStringNotContainsString('Unable to find image', $text);
        $this->assertStringNotContainsString('npm warn', $text);
    }

    public function test_without_noise_keeps_every_line_that_says_something(): void
    {
        $sentence = "Failed to start app: build failed\nnpm error code 1\nnpm error path /app | Set FOO";

        $this->assertSame($sentence, FailureOutput::withoutNoise($sentence));
        $this->assertSame('Deploy failed on purpose', FailureOutput::withoutNoise("  Deploy failed on purpose\n"));
        // All noise: the output itself, not nothing.
        $this->assertSame('npm warn deprecated x', FailureOutput::withoutNoise('npm warn deprecated x'));
    }

    /**
     * A host compile's output when a cgo-only dependency is missing a C
     * compiler: cmd/go names it on a line of its own, with no `imports` in
     * front, and no CAUSE pattern knew that line -- so the region stayed on
     * the whole tail and the deploy reported a raw go error (ongrid, engine
     * 2.3.0).
     */
    public function test_a_go_dependency_excluded_by_a_build_constraint_leads(): void
    {
        $output = "Fetching base image golang:1.25-alpine\n"
            . "Pulled base image golang:1.25-alpine\n"
            . "Compiling application on host\n"
            . "Host build network: panelalpha-build (internet only)\n"
            . "Host build image: golang:1.25-alpine\n"
            . "ERROR: Unable to open log: Permission denied\n"
            . 'github.com/yalue/onnxruntime_go: build constraints exclude all Go files in '
            . '/var/cache/pa-js/go/mod/github.com/yalue/onnxruntime_go@v1.7.0';

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('github.com/yalue/onnxruntime_go: build constraints', $region);
        $this->assertSame('go-cgo-required', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * flexisip (CentOS 7 base) and publify (selma's bindgen): the cause is in the failed step's own output above
     * `#N ERROR:`, so the region starts there.
     * ogres: the failed step printed 134 lines, npm's reason in the first ones.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function stepCauses(): array
    {
        return [
            'yum mirrorlist gone' => ['flexisip', 'package-archive-gone', 'Could not resolve host: mirrorlist.centos.org'],
            'bindgen without libclang' => ['publify', 'rust-build-tool-missing', 'Unable to find libclang'],
            // ogres (compose): npm 11's EUSAGE block is longer than the step lines kept, its reason at the top.
            'npm lockfile out of sync, usage longer than the kept step' => ['ogres-npm-lockfile', 'npm-lockfile-out-of-sync', 'are in sync'],
        ];
    }

    #[DataProvider('stepCauses')]
    public function test_the_failed_steps_own_cause_leads_over_its_exit_code(string $app, string $rule, string $line): void
    {
        $dir = dirname(__DIR__, 3).'/fixtures/failure-output/';
        // As AppLauncher::failureOutput() hands it over: the step, then stderr.
        $raw = FailureOutput::failedBuildStep((string) file_get_contents($dir.$app.'.stdout'))
            ."\n".file_get_contents($dir.$app.'.stderr');

        $region = FailureOutput::select($raw);

        $this->assertStringContainsString($line, $region);
        $this->assertSame($rule, DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * Musable: the failed step's own npm error block carries GitHub's refusal of
     * youtube-dl-exec's postinstall download, so the region has to reach that block and not stop at the exit code.
     */
    public function test_a_step_whose_install_script_was_rate_limited_leads_with_the_refusal(): void
    {
        $address = TestNetwork::public(132);
        $output = "#15 22.53 npm error code 1\n"
            . "#15 22.63 npm error path /app/backend/node_modules/youtube-dl-exec\n"
            . "#15 22.63 npm error command sh -c node scripts/postinstall.js\n"
            . "#15 22.63 npm error Error: {\n"
            . '#15 22.63 npm error   "message": "API rate limit exceeded for '.$address
            . '. (But here\'s the good news: Authenticated requests get a higher rate limit)",'."\n"
            . "#15 22.63 npm error }\n"
            . "#15 22.63 npm error A complete log of this run can be found in: /root/.npm/_logs/2026-12-02T12_12_45_000Z-debug-0.log\n"
            . "#15 ERROR: process \"/bin/sh -c npm ci && npm cache clean --force\" did not complete successfully: exit code: 1\n";

        $region = FailureOutput::select($output);

        $this->assertStringContainsString('API rate limit exceeded', $region);
        $this->assertSame('github-rate-limited', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    public function test_a_step_whose_output_names_nothing_keeps_the_error_line_region(): void
    {
        $output = "#7 1.2 doing things\n#7 1.3 still doing things\n"
            ."#7 ERROR: process \"/bin/sh -c make\" did not complete successfully: exit code: 2\n"
            .'failed to solve: process "/bin/sh -c make" did not complete successfully: exit code: 2';

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('#7 ERROR:', $region);
        $this->assertSame('build-step-failed', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * InsightFlare (tanstack-start): pnpm installed the project, its Cloudflare-only `build` script refused to run, and pnpm
     * ended with `ELIFECYCLE`; the cause is the failed script, not the install listing above it. The output is the real
     * build log with the listing cut short, keeping pnpm's thin spaces (U+2009) around ELIFECYCLE.
     */
    public function test_a_failed_package_script_leads_not_the_install_listing(): void
    {
        $output = <<<'OUT'
        Progress: resolved 812, reused 0, downloaded 75, added 75
        Packages: +75
        ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
        dependencies:
        + maplibre-gl 6.15.0
        + motion 12.43.0
        + react 19.3.1
        + zod 4.6.7
        devDependencies:
        + @types/react 19.3.0
        + vite 8.3.5
        Done in 6.7s using pnpm v10.33.0

        > insightflare@0.7.1 build /app
        > tsx scripts/build.ts --target cf

        [2026-11-22 08:19:41.262][INFO] Target: cf
        [2026-11-22 08:19:41.262][INFO] Environment: local
        [2026-11-22 08:19:41.262][ERR!] Target/environment mismatch.
        [2026-11-22 08:19:41.263][ERR!] Target: cf
        [2026-11-22 08:19:41.263][ERR!] Current environment: local
        [2026-11-22 08:19:41.263][ERR!] Use `pnpm run build:local` locally.
        [2026-11-22 08:19:41.264][ERR!] Refusing to run build:cf here.
         ELIFECYCLE  Command failed with exit code 1.
        OUT;

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('> insightflare@0.7.1 build /app', $region);
        $this->assertStringContainsString('[ERR!] Target/environment mismatch.', $region);
        $this->assertStringContainsString('Refusing to run build:cf here.', $region);
        $this->assertStringNotContainsString('+ maplibre-gl', $region);
    }

    /** The install summary alone is progress: what the script printed after it still leads when nothing announces a cause. */
    public function test_pnpm_install_summary_never_becomes_the_headline(): void
    {
        $output = "Scope: all 3 workspace projects\nLockfile is up to date, resolution step is skipped\n"
            . "Progress: resolved 951, reused 0, downloaded 27, added 22\nPackages: +951\n"
            . str_repeat('+', 80) . "\n+ maplibre-gl 6.15.0\n+ react 19.3.1\nDone in 22.7s using pnpm v10.33.0\n"
            . "> insightflare@0.7.1 build /app\nThe build refused to run here.\n";

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('> insightflare@0.7.1 build /app', $region);
        $this->assertStringNotContainsString('+ maplibre-gl', $region);
        $this->assertStringNotContainsString('Progress:', $region);
    }

    /** Compose names the refused image on its own line; the daemon's error under it does not. */
    public function test_a_refused_pull_keeps_the_image_compose_names(): void
    {
        $output = "Image ghcr.io/incognitocoder/tx-ui:latest Pulling\n"
            . "Image ghcr.io/incognitocoder/tx-ui:latest Error error from registry: denied\ndenied\n"
            . "Error response from daemon: error from registry: denied\ndenied";

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('Image ghcr.io/incognitocoder/tx-ui:latest Error', $region);
        $this->assertStringContainsString('ghcr.io refused it', (string) DeployFailureExplainer::explain($region));
    }

    /** The engine's sentence names the container holding the port; the daemon's bind error under it does not. */
    public function test_a_held_port_keeps_the_sentence_naming_its_holder(): void
    {
        $bind = 'Error response from daemon: failed to set up container networking: driver failed programming external '
            . 'connectivity on endpoint project-web-1 (63657d0c): Bind for '.TestNetwork::ANY.':8080 failed: port is already allocated';
        $output = "Port 8080 is already allocated inside the account by the container holder, so the new version could "
            . "not start. Stop that container and deploy again.\nContainer project-web-1 Starting\n{$bind}\n{$bind}";

        $this->assertStringStartsWith('Port 8080 is already allocated inside the account by the container holder', FailureOutput::select($output));
    }

    /** @return array<string, array{string, string}> */
    public static function installHooksMissingATool(): array
    {
        return [
            'bash' => ["bun install v1.4.5 (a7733435c)\nResolving dependencies\nSaved lockfile\n\$ npm --version\n"
                . "/usr/bin/bash: line 1: npm: command not found\nerror: preinstall script from \"fxv-bun-hook\" exited with 127", 'the npm command'],
            'sh' => ["bun install v1.4.5\nResolving dependencies\n\$ npm ci\n/bin/sh: 1: npm: not found\n"
                . "error: preinstall script from \"stratos\" exited with 127", 'the npm command'],
            'exited null' => ["bun install v1.4.5\n\$ bun scripts/prepare.ts\nerror: go mod vendor exited null\n"
                . "error: prepare script from \"spacewave\" exited with 1", '`go mod vendor`'],
        ];
    }

    /** The hook's exit line names no tool: the line above it does, and the reported region keeps it. */
    #[DataProvider('installHooksMissingATool')]
    public function test_an_install_hook_missing_a_tool_is_named_through_the_selected_region(string $stderr, string $tool): void
    {
        $region = FailureOutput::select(FailureOutput::fromStreams($stderr, ''));

        $this->assertStringContainsString("it runs {$tool}", (string) DeployFailureExplainer::explain($region));
    }

    /**
     * parsec-cloud, as Cargo prints it: `libdbus-sys`'s build script echoes twenty-odd
     * `cargo:rerun-if-env-changed=` directives before pkg-config's answer; the region reaches past them to the probe,
     * so the explainer names crate and library.
     */
    public function test_a_rust_build_script_region_reaches_past_cargos_directives_to_its_stderr(): void
    {
        $directives = implode("\n", array_map(
            static fn (string $v): string => "  cargo:rerun-if-env-changed={$v}",
            ['DBUS_1_NO_PKG_CONFIG', 'PKG_CONFIG_x86_64-unknown-linux-gnu', 'PKG_CONFIG_x86_64_unknown_linux_gnu', 'HOST_PKG_CONFIG',
                'PKG_CONFIG', 'DBUS_1_STATIC', 'DBUS_1_DYNAMIC', 'PKG_CONFIG_ALL_STATIC', 'PKG_CONFIG_ALL_DYNAMIC',
                'PKG_CONFIG_PATH_x86_64-unknown-linux-gnu', 'PKG_CONFIG_PATH', 'PKG_CONFIG_LIBDIR', 'PKG_CONFIG_SYSROOT_DIR']
        ));
        $output = "   Compiling libdbus-sys v0.2.5\n"
            . "error: failed to run custom build command for `libdbus-sys v0.2.5`\n\n"
            . "Caused by:\n"
            . "  process didn't exit successfully: `/app/target/release/build/libdbus-sys/3925e988368c8d61/out/build_script_build` (exit status: 101)\n"
            . "  --- stdout\n"
            . "  cargo:rerun-if-changed=build.rs\n"
            . "  cargo:rerun-if-changed=build_vendored.rs\n"
            . $directives . "\n"
            . "  cargo:warning=dbus-1 was not found\n"
            . "  --- stderr\n"
            . "  pkg_config failed:\n"
            . "  pkg-config exited with status code 1\n"
            . "  > PKG_CONFIG_ALLOW_SYSTEM_LIBS=1 PKG_CONFIG_ALLOW_SYSTEM_CFLAGS=1 pkg-config --libs --cflags dbus-1 'dbus-1 >= 1.6'\n"
            . "  pkg-config output:\n"
            . "  Package dbus-1 was not found in the pkg-config search path.\n"
            . "  Perhaps you should add the directory containing `dbus-1.pc'\n"
            . "  to the PKG_CONFIG_PATH environment variable\n"
            . "  Package 'dbus-1', required by 'virtual:world', not found\n"
            . "  The system library `dbus-1` required by crate `libdbus-sys` was not found.\n"
            . "  thread 'main' (5459) panicked at libdbus-sys-0.2.5/build.rs:25:9:\n"
            . "  explicit panic\n";

        $region = FailureOutput::select($output);
        $match = DeployFailureExplainer::match($region);

        $this->assertStringNotContainsString('cargo:rerun-if', $region);
        $this->assertStringContainsString('cargo:warning=dbus-1 was not found', $region, "a script's own warning is kept");
        $this->assertStringContainsString("pkg-config --libs --cflags dbus-1 'dbus-1 >= 1.6'", $region);
        $this->assertSame('rust-build-script-system-library', $match['rule'] ?? null);
        $this->assertStringContainsString('The Rust dependency `libdbus-sys` needs the system library `dbus-1` 1.6 or newer', $match['message']);
    }

    /**
     * kwant, a compose build of the project's own crate: its build script lists seven
     * `cargo:rerun-if-changed=` paths, then panics because the Dockerfile's build stage never copied a file it reads. The region
     * kept only the directives, so the stored sentence said nothing; without them it reaches the panic, which the rule quotes.
     */
    public function test_a_project_build_script_panic_below_cargos_directives_is_quoted(): void
    {
        $output = <<<'OUT'
        #46 332.1    Compiling argon2 v0.5.3
        #46 338.7 error: failed to run custom build command for `kwnt v0.10.10 (/app)`
        #46 338.7
        #46 338.7 Caused by:
        #46 338.7   process didn't exit successfully: `/app/target/release/build/kwnt-0d1/build-script-build` (exit status: 101)
        #46 338.7   --- stdout
        #46 338.7   cargo:rerun-if-changed=packs
        #46 338.7   cargo:rerun-if-changed=build.rs
        #46 338.7   cargo:rerun-if-changed=build_manual.rs
        #46 338.7   cargo:rerun-if-changed=docs/manual
        #46 338.7   cargo:rerun-if-changed=site-src
        #46 338.7   cargo:rerun-if-changed=frontend/src/whatsnew
        #46 338.7   cargo:rerun-if-changed=CHANGELOG.md
        #46 338.7
        #46 338.7   --- stderr
        #46 338.7
        #46 338.7   thread 'main' (5980) panicked at build_manual.rs:537:40:
        #46 338.7   CHANGELOG.md is in the kwant manual: Os { code: 2, kind: NotFound, message: "No such file or directory" }
        #46 338.7   note: run with `RUST_BACKTRACE=1` environment variable to display a backtrace
        #46 338.7 warning: build failed, waiting for other jobs to finish...
        #46 ERROR: process "/bin/sh -c cargo build --release --locked --bin kwnt" did not complete successfully: exit code: 101
        OUT;

        $region = FailureOutput::select($output);
        $match = DeployFailureExplainer::match($region);

        $this->assertStringNotContainsString('cargo:rerun-if', $region);
        $this->assertSame('rust-build-script-failed', $match['rule'] ?? null);
        $this->assertStringContainsString("The project's Rust crate `kwnt v0.10.10 (/app)`", $match['message']);
        $this->assertStringContainsString('It said: CHANGELOG.md is in the kwant manual: Os { code: 2, kind: NotFound', $match['message']);
    }

    /**
     * chirpstack: cargo's `could not compile` summary and the warnings after it are not the cause. The error is rustc's,
     * forty lines up: the `#[derive(RustEmbed)]` folder `../ui/build`, a frontend build output the repository does not hold.
     */
    public function test_rustcs_error_leads_over_cargos_summary_and_the_warnings_after_it(): void
    {
        $region = FailureOutput::select((string) file_get_contents(self::fixture('chirpstack.stderr')));

        $this->assertStringStartsWith("error: #[derive(RustEmbed)] folder '/app/chirpstack/../ui/build' does not exist.", $region);
        $this->assertStringContainsString('#[folder = "../ui/build"]', $region);
        $this->assertStringContainsString('error: could not compile `chirpstack` (bin "chirpstack") due to 2 previous errors', $region);
        $this->assertStringNotContainsString('dwell_time_400ms', $region);
        $match = DeployFailureExplainer::match($region);
        $this->assertSame('rust-compile-failed', $match['rule'] ?? null);
        $this->assertStringContainsString('`chirpstack`', $match['message'] ?? '');
    }

    /** omni: a coded rustc error three lines above the summary, then cargo's unused-dependency warnings. */
    public function test_a_coded_rustc_error_leads_and_cargos_warning_blocks_are_dropped(): void
    {
        $region = FailureOutput::select((string) file_get_contents(self::fixture('omni.stderr')));

        $this->assertStringStartsWith('error[E0063]: missing field `admin_access` in initializer of `SearchRequest`', $region);
        $this->assertStringContainsString('--> benchmarks/src/search_client/mod.rs:84:5', $region);
        $this->assertStringContainsString('error: could not compile `omni-benchmarks` (bin "benchmark") due to 1 previous error', $region);
        $this->assertStringNotContainsString('unused dependency', $region);
        $this->assertStringNotContainsString('build failed, waiting for other jobs', $region);
        $this->assertSame('rust-compile-failed', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * artcraft-services: cargo 1.100 prints its manifest warnings after the summary, enough of them to fill
     * the whole window, so nothing in it announced a cause and the signature was eighty lines of `unused dependency`.
     */
    public function test_a_crate_whose_summary_the_warnings_pushed_out_of_the_window_is_still_reported_by_its_error(): void
    {
        $lines = [
            'Compiling mysql_queries v0.1.0 (/app/crates/lib/mysql_queries)',
            'error: error communicating with database: Connection refused (os error 111)',
            '  --> crates/lib/mysql_queries/src/queries/users/get_user.rs:42:15',
            '   |',
            '42 |     let row = sqlx::query_as!(',
            '   |               ^^^^^^^^^^^^^^^',
            '   = note: this error originates in the macro `$crate::sqlx_macros::expand_query` (in Nightly builds, run with -Z macro-backtrace for more info)',
            'error: could not compile `mysql_queries` (lib) due to 503 previous errors',
            'warning: build failed, waiting for other jobs to finish...',
        ];
        for ($i = 0; $i < 22; $i++) {
            array_push(
                $lines,
                "warning: unused dependency `crate{$i}`",
                "--> crates/workspace-build-acceleration/Cargo.toml:{$i}:1",
                '|',
                "{$i} | crate{$i} = \"1\"",
                '| ^^^^^^^^^^^^',
                '|',
                "help: consider removing the dependency on `crate{$i}`",
            );
        }

        $region = FailureOutput::select(implode("\n", $lines));

        $this->assertStringStartsWith('error: error communicating with database: Connection refused (os error 111)', $region);
        $this->assertStringContainsString('error: could not compile `mysql_queries` (lib)', $region);
        $this->assertStringNotContainsString('unused dependency', $region);
        $this->assertSame('rust-compile-failed', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /** In an image build the step's own failure lines below the summary stay in the region, BuildKit's prefixes included. */
    public function test_a_rustc_error_in_an_image_build_keeps_the_steps_failure_below_it(): void
    {
        $output = "#14 61.2    Compiling app v0.1.0 (/src)\n"
            ."#14 63.0 error[E0425]: cannot find value `config` in this scope\n"
            ."#14 63.0   --> src/main.rs:12:5\n"
            ."#14 63.0    |\n"
            ."#14 63.0 12 |     config.port\n"
            ."#14 63.0    |     ^^^^^^ not found in this scope\n"
            ."#14 63.1 warning: unused import: `std::env`\n"
            ."#14 63.1  --> src/main.rs:1:5\n"
            ."#14 63.2 error: could not compile `app` (bin \"app\") due to 1 previous error\n"
            ."#14 ERROR: process \"/bin/sh -c cargo build --release\" did not complete successfully: exit code: 101\n"
            ."------\n"
            .'failed to solve: process "/bin/sh -c cargo build --release" did not complete successfully: exit code: 101';

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('#14 63.0 error[E0425]: cannot find value `config` in this scope', $region);
        $this->assertStringContainsString('#14 ERROR: process', $region);
        $this->assertStringNotContainsString('unused import', $region);
        $this->assertSame('rust-compile-failed', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /** A summary with no rustc error above it (a linker or a killed rustc says why below it) keeps the region it always had. */
    public function test_a_summary_with_no_rustc_error_above_keeps_its_region(): void
    {
        $output = "Compiling app v0.1.0 (/app)\n"
            ."error: could not compile `app` (bin \"app\")\n"
            ."Caused by:\n"
            ."process didn't exit successfully: `rustc --crate-name app src/main.rs` (signal: 9, SIGKILL: kill)";

        $this->assertStringStartsWith('error: could not compile `app` (bin "app")', FailureOutput::select($output));
    }

    private static function fixture(string $name): string
    {
        return dirname(__DIR__, 3).'/fixtures/failure-output/'.$name;
    }

    private const TYPESCRIPT_WARNING = "src/cart.ts(12,5): error TS2532: Object is possibly 'undefined'.";

    /** `tsc || true` prints its errors and the build carries on: what stops it later is the reason. */
    public function test_a_typescript_error_the_build_went_past_does_not_lead(): void
    {
        $chunks = implode("\n", array_map(static fn (int $n): string => "rendering chunk {$n}", range(1, 30)));
        $npm = "npm error code E404\nnpm error 404 Not Found - GET https://registry.npmjs.org/nope";

        $log = "> tsc || true\n".self::TYPESCRIPT_WARNING."\n{$chunks}\n{$npm}";

        $this->assertStringStartsWith('npm error code E404', FailureOutput::select($log));
        $this->assertSame($npm, FailureOutput::causeLines($log));
        $this->assertSame('npm error code E404', FailureOutput::causeLine($log));
    }

    /** The error of a build step that passed says nothing about the step that did not. */
    public function test_a_typescript_error_of_another_build_step_does_not_lead(): void
    {
        $log = '#8 2.1 '.self::TYPESCRIPT_WARNING."\n#8 DONE 3.0s\n#9 0.4 the disk of the moon is missing\n"
            .'#9 ERROR: process "/bin/sh -c ./prepare" did not complete successfully: exit code: 3';

        $this->assertStringNotContainsString('TS2532', FailureOutput::select($log));
        $this->assertSame('build-step-failed', DeployFailureExplainer::match(FailureOutput::select($log))['rule'] ?? null);
    }

    /** A cause only the explainer's rules know keeps its rule: no line pattern announces it. */
    public function test_a_failure_a_rule_names_wins_over_a_typescript_error_above_it(): void
    {
        $log = '#9 2.1 '.self::TYPESCRIPT_WARNING."\n".implode("\n", array_map(static fn (int $n): string => "#9 3.0 chunk {$n}", range(1, 20)))
            ."\n#9 9.0 /bin/sh: 1: uv: not found\n".'#9 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 127';

        $this->assertSame('build-command-missing', DeployFailureExplainer::match(FailureOutput::select($log), $log)['rule'] ?? null);
    }

    /** @return array<string, array{string, string}> */
    public static function typescriptFailures(): array
    {
        $five = "src/cart.ts(12,5): error TS18048: 'cart.items' is possibly 'undefined'.";

        return [
            'pnpm in a turborepo task' => ["@acme/web:build: {$five}\n@acme/web:build:  ELIFECYCLE  Command failed with exit code 2.\n ELIFECYCLE  Command failed with exit code 1.", '@acme/web:build: '.$five],
            'yarn in a turborepo task' => ["@acme/web:build: {$five}\n@acme/web:build: error Command failed with exit code 2.", '@acme/web:build: '.$five],
            'an npm workspace' => ["> web@1.0.0 build\n> tsc\n{$five}\nnpm error Lifecycle script `build` failed with error:\nnpm error code 2\n"
                ."npm error path /app/web\nnpm error workspace web@1.0.0\nnpm error location /app/web\nnpm error command failed\nnpm error command sh -c tsc", $five],
            'a build step' => ["#9 1.2 {$five}\n#9 ERROR: process \"/bin/sh -c npm run build\" did not complete successfully: exit code: 2\n"
                .'failed to solve: process "/bin/sh -c npm run build" did not complete successfully: exit code: 2', '#9 1.2 '.$five],
        ];
    }

    #[DataProvider('typescriptFailures')]
    public function test_a_typescript_error_leads_when_only_exit_reports_follow(string $log, string $first): void
    {
        $this->assertSame($first, strtok(FailureOutput::select($log), "\n"));
    }

    public function test_a_failed_steps_tail_keeps_its_typescript_error(): void
    {
        $log = '#9 1.2 '.self::TYPESCRIPT_WARNING."\n#9 ERROR: process \"/bin/sh -c npm run build\" did not complete successfully: exit code: 2";

        $this->assertSame(self::TYPESCRIPT_WARNING, FailureOutput::failedStepTail($log));
    }
}
