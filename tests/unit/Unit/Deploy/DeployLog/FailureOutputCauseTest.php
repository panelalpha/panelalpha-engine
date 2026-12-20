<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;

/**
 * A step's own line that names the cause has to lead the region select()
 * hands the explainer. When only BuildKit's `#N ERROR:` below it announced
 * itself, the region started there and the explainer saw the exit code alone.
 */
class FailureOutputCauseTest extends TestCase
{
    /**
     * minthcm, the step output as logged: the account daemon's
     * libnetwork socket was missing, so runc could not start the RUN step.
     */
    public function test_a_runc_run_failure_leads_over_the_steps_error_line(): void
    {
        $output = <<<'OUT'
#9 9.115 Fetched 17.1 MB in 1s (33.8 MB/s)
#9 DONE 23.9s
#10 [ 5/12] COPY docker/config/php-minthcm.ini /etc/php/8.2/mods-available/php-minthcm.ini
#11 [ 6/12] RUN ln -s /etc/php/8.2/mods-available/php-minthcm.ini /etc/php/8.2/cli/conf.d/20-minthcm.ini
#11 0.190 runc run failed: unable to start container process: error during container init: error running prestart hook #0: exit status 1, stdout: , stderr: dial unix /var/run/docker/libnetwork/fbd506163a34.sock: connect: no such file or directory
#11 0.190
#11 ERROR: process "/bin/sh -c ln -s /etc/php/8.2/mods-available/php-minthcm.ini /etc/php/8.2/cli/conf.d/20-minthcm.ini" did not complete successfully: exit code: 1
WARNING: current commit information was not captured by the build: failed to read current commit information with git rev-parse --is-inside-work-tree
failed to receive status: rpc error: code = Unavailable desc = error reading from server: EOF
OUT;

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('#11 0.190 runc run failed:', $region);
        $this->assertSame('build-daemon-fault', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    public function test_runc_create_still_leads(): void
    {
        $output = "#5 0.101 runc create failed: unable to start container process: exec: \"/bin/sh\": no such file\n"
            . "#5 ERROR: process \"/bin/sh -c true\" did not complete successfully: exit code: 1\n";

        $this->assertStringStartsWith('#5 0.101 runc create failed:', FailureOutput::select($output));
    }

    /**
     * hitobito, the failed step and compose's stderr from a deploy log:
     * `rails locales:patch_de` loads a rake task requiring annotate_rb, a gem
     * in the `metrics` group the Dockerfile's BUNDLE_WITHOUT leaves out. The
     * explainer is given what AppLauncher hands it: the step's own tail, then stderr.
     */
    public function test_a_ruby_load_error_names_the_missing_gem(): void
    {
        $dir = __DIR__ . '/../../../fixtures/failure-output/';
        $step = FailureOutput::failedBuildStep((string) file_get_contents($dir . 'hitobito.stdout'));
        $this->assertStringContainsString('LoadError: cannot load such file -- annotate_rb', $step);

        $region = FailureOutput::select($step . "\n" . (string) file_get_contents($dir . 'hitobito.stderr'));
        $match = DeployFailureExplainer::match($region);

        $this->assertStringStartsWith('#17 51.95 LoadError: cannot load such file -- annotate_rb', $region);
        $this->assertSame('ruby-gem-not-loaded', $match['rule'] ?? null);
        $this->assertStringContainsString('`annotate_rb`', $match['message']);
    }

    /**
     * CtrlSpice/otel-desktop-viewer, as logged: Vite 8 on Rolldown reports the failure at the top of the step's output and
     * ends on the aggregate error's stack and Node's `errors: [Getter/Setter]`. The region has to reach the unresolved
     * import above them, or the explainer sees only the exit code.
     */
    public function test_a_vite_build_report_leads_with_its_own_error_banner(): void
    {
        $output = <<<'OUT'
#18 [frontend 6/6] RUN npm run build
#18 1.523 vite v8.3.8 building client environment for production...
#18 21.07 ✓ 8429 modules transformed.
#18 21.08 ✗ Build failed in 19.55s
#18 21.08 error during build:
#18 21.08 Build failed with 1 error:
#18 21.08
#18 21.08 [UNRESOLVED_IMPORT] Could not resolve '../../../../../../third_party/madoromi/color' in src/utils/colours/graph-ink-family.ts
#18 21.08    ╭─[ src/utils/colours/graph-ink-family.ts:2:46 ]
#18 21.08     │
#18 21.08   2 │ import { linearToOklab, srgb8ToLinear } from "../../../../../../third_party/madoromi/color";
#18 21.08     │                                              ───────────────────────┬──────────────────────
#18 21.08     │                                                                     ╰──────────────────────── Module not found.
#18 21.08     │
#18 21.08     at aggregateBindingErrorsIntoJsError (file:///frontend/node_modules/rolldown/dist/shared/error-CLo6EJKG.mjs:50:18)
#18 21.08     at async buildEnvironment (file:///frontend/node_modules/vite/dist/node/chunks/node.js:34787:66)
#18 21.08     at async CAC.<anonymous> (file:///frontend/node_modules/vite/dist/node/cli.js:789:3) {
#18 21.08   errors: [Getter/Setter]
#18 21.08 }
#18 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1
OUT;

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('#18 21.08 error during build:', $region);
        $this->assertStringContainsString("[UNRESOLVED_IMPORT] Could not resolve '../../../../../../third_party/madoromi/color'", $region);
        $this->assertSame('vite-unresolved-import', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /** What a tail that kept only the import lines still announces, without the banner above them. */
    public function test_an_unresolved_import_leads_when_the_banner_was_cut_away(): void
    {
        $output = "#12 3.4  24 │ import('../../../../docs/architecture/data-model.md?raw'),\n"
            . "#12 3.4 [UNRESOLVED_IMPORT] Could not resolve '../../../../docs/architecture/data-model.md?raw' in src/services/assistant/provider/docs.ts\n"
            . "#12 ERROR: process \"/bin/sh -c npm run build\" did not complete successfully: exit code: 1\n";

        $this->assertStringStartsWith("#12 3.4 [UNRESOLVED_IMPORT]", FailureOutput::select($output));
    }

    /**
     * github.com/superserve-ai/superserve, the host build's stderr on Engine 2.3.0 (Monitoring problem group d500a1b8df0e2075): the
     * project's turbo `build` enters a Python workspace package whose script calls `uv`. Bun and Turborepo then print their own exit
     * lines, and the region began at Turborepo's — five lines below the one line that names the missing program.
     */
    public function test_a_missing_build_program_survives_the_task_runners_exit_lines(): void
    {
        $output = <<<'OUT'
@superserve/python-sdk:build: $ uv build --package superserve
@superserve/ui-docs:build: $ tsc -b && vite build
@superserve/console:build: $ bun run check:promotion-config && next build && node scripts/check-prebuilt-auth.mjs
@superserve/sdk:build: $ tsup
@superserve/python-sdk:build: /usr/bin/bash: line 1: uv: command not found
@superserve/python-sdk:build: error: script "build" exited with code 127
@superserve/console:build: $ node scripts/check-promotion-config.mjs
Tasks:    0 successful, 4 total
Cached:    0 cached, 4 total
Time:    242ms
Failed:    @superserve/python-sdk#build
@superserve/python-sdk#build:  ERROR  command (/app/packages/python-sdk) /usr/local/bin/bun run build exited (127)
ERROR  run failed: command  exited (127)
error: script "build" exited with code 127
OUT;

        $region = FailureOutput::select($output);
        $match = DeployFailureExplainer::match($region);

        $this->assertStringContainsString('uv: command not found', $region);
        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('`uv`', $match['message']);
    }

    /**
     * UniVA's OpenCut: the cause is webpack's `Module not found`, which no rule knows, so the region stays the runner's own line.
     */
    public function test_a_cause_no_rule_knows_keeps_the_runners_line(): void
    {
        $output = <<<'OUT'
opencut:build: Failed to compile.
opencut:build: ../../packages/auth/src/server.ts
opencut:build: Module not found: Can't resolve '@upstash/redis'
opencut:build: > Build failed because of webpack errors
opencut:build: error: script "build" exited with code 1
Tasks:    0 successful, 1 total
Failed:    opencut#build
opencut:build: ERROR: command finished with error: command (/app/apps/web) /usr/local/bin/bun run build exited (1)
opencut#build: command (/app/apps/web) /usr/local/bin/bun run build exited (1)
ERROR  run failed: command  exited (1)
error: script "build" exited with code 1
OUT;

        $this->assertSame('error: script "build" exited with code 1', FailureOutput::select($output));
    }

    /** A lone wrapper line still has to be what the deploy reports: there is nothing else to quote. */
    public function test_a_lone_exit_summary_is_still_selected(): void
    {
        $this->assertSame('error: script "build" exited with code 1', FailureOutput::select('error: script "build" exited with code 1'));
    }

    /**
     * The host compile's stderr held only the runner's exit line on the VM that reproduced superserve, and the program the script could
     * not find was on stdout. The region the explainer can explain is the one the deploy reports.
     */
    public function test_the_stream_the_explainer_can_explain_is_the_one_reported(): void
    {
        $stderr = "[0.01ms] \".env\"\nSaved lockfile\n$ turbo run build\nERROR  run failed: command  exited (127)\n"
            ."error: script \"build\" exited with code 127";
        $stdout = "$ turbo run build\n@superserve/python-sdk:build: $ uv build --package superserve\n"
            ."@superserve/python-sdk:build: /usr/bin/bash: line 1: uv: command not found\n"
            ."@superserve/python-sdk:build: error: script \"build\" exited with code 127";

        $this->assertStringContainsString('uv: command not found', FailureOutput::fromStreams($stderr, $stdout));
        $this->assertSame('build-command-missing', DeployFailureExplainer::match(FailureOutput::fromStreams($stderr, $stdout))['rule'] ?? null);
    }

    /** stderr still wins when neither stream explains itself, as it always did. */
    public function test_stderr_is_kept_when_no_rule_explains_either_stream(): void
    {
        $stderr = "[18:02:31] 'update-licenses' errored after 24 ms\n"
            ."    at ChildProcess.handleSubShellExit (/app/node_modules/gulp-run/command.js:166:13)";

        $this->assertStringStartsWith(
            "[18:02:31] 'update-licenses' errored",
            FailureOutput::fromStreams($stderr, "added 574 packages\n")
        );
    }

    /**
     * github.com/codecentric/spring-boot-admin: the build fails in the frontend plugin's `npm ci`, and all stderr holds
     * is the Apache client's java.util.logging cookie notice, which says nothing about the build; Maven's `[ERROR]` line
     * on stdout is the cause.
     */
    public function test_a_java_util_logging_warning_hands_over_to_mavens_failure(): void
    {
        $stderr = "Nov 21, 2026 7:41:40 PM org.apache.http.client.protocol.ResponseProcessCookies processCookies\n"
            .'WARNING: Invalid cookie header: "set-cookie: ***; HttpOnly; SameSite=None; Partitioned; Secure; Path=/; '
            ."Domain=npmjs.org; Expires=Sat, 21 Nov 2026 20:11:40 GMT\". Invalid 'expires' attribute: Sat, 21 Nov 2026 20:11:40 GMT\n"
            ."mkdir: cannot create directory ‘/root’: Permission denied\n";
        $stdout = "[INFO] BUILD FAILURE\n"
            .'[ERROR] /app/spring-boot-admin-server-ui/node/node: error while loading shared libraries: libatomic.so.1: cannot open shared object file: No such file or directory'."\n"
            ."[ERROR] Failed to execute goal com.github.eirslett:frontend-maven-plugin:2.0.2:npm (npm-install) on project spring-boot-admin-server-ui: Failed to run task: 'npm ci' failed.\n";

        $this->assertSame('', FailureOutput::select($stderr), 'a logging context line and a warning are not a cause');

        $text = FailureOutput::fromStreams($stderr, $stdout);

        $this->assertStringStartsWith('[ERROR] /app/spring-boot-admin-server-ui/node/node:', $text);
        $this->assertStringNotContainsString('Invalid cookie header', $text);
        $this->assertSame('build-image-missing-library', DeployFailureExplainer::match($text)['rule'] ?? null);
    }

    /**
     * github.com/wushuo894/ani-rss: the same missing library, printed by Maven behind `[INFO]` because the plugin relays its
     * child's stderr. `[INFO]` is noise, so the one line naming the cause was dropped and the goal below it led instead.
     */
    public function test_a_loader_error_behind_mavens_info_prefix_still_leads(): void
    {
        $output = <<<'OUT'
        [INFO] Running 'pnpm install --frozen-lockfile' in /app/ani-rss-ui
        [INFO] /app/ani-rss-ui/node/node: error while loading shared libraries: libatomic.so.1: cannot open shared object file: No such file or directory
        [INFO] ------------------------------------------------------------------------
        [INFO] BUILD FAILURE
        [INFO] ------------------------------------------------------------------------
        [ERROR] Failed to execute goal com.github.eirslett:frontend-maven-plugin:2.0.1:pnpm (install) on project ani-rss-ui: Failed to run task: 'pnpm install --frozen-lockfile' failed.
        OUT;

        $this->assertStringStartsWith(
            '[INFO] /app/ani-rss-ui/node/node: error while loading shared libraries',
            FailureOutput::select($output)
        );
    }

    /**
     * antiwork/gumroad: a tail that kept the load failure but not the `error during build:` banner above it still leads
     * with it, so the explainer names the file rather than the exit code.
     */
    public function test_an_unloadable_dependency_leads_when_the_banner_was_cut_away(): void
    {
        $output = "#18 164.2 [UNLOADABLE_DEPENDENCY] Could not load app/javascript/utils/routes\n"
            ."#18 164.2    ╭─[ app/javascript/data/view_event.ts:4:25 ]\n"
            ."#18 164.2    │                                  ╰─────────── No such file or directory (os error 2)\n"
            ."#18 ERROR: process \"/bin/sh -c npm run build\" did not complete successfully: exit code: 1\n";

        $region = FailureOutput::select($output);

        $this->assertStringStartsWith('#18 164.2 [UNLOADABLE_DEPENDENCY]', $region);
        $this->assertSame('vite-unloadable-dependency', DeployFailureExplainer::match($region)['rule'] ?? null);
    }

    /**
     * github.com/magic-akari/lrc-maker, Engine 2.5.3, the log as Monitoring kept it: the region is the failed step's, the stage's
     * `FROM node:lts` and `Dockerfile:5` are only in the whole output, and the sentence has to name the dropped corepack.
     */
    public function test_corepack_missing_in_a_repository_dockerfile_is_explained_from_the_whole_build_output(): void
    {
        $output = <<<'OUT'
#7 [builder 1/6] FROM docker.io/library/node:lts@sha256:0123abcd
#7 DONE 16.1s
#8 [stage-1 2/3] RUN apk update && apk upgrade
#8 1.974 OK: 59.7 MiB in 72 packages
#8 DONE 2.1s
#9 [builder 2/6] WORKDIR /app
#9 DONE 0.1s
#10 [builder 3/6] COPY . .
#10 DONE 0.1s
#11 [builder 4/6] RUN corepack enable
#11 0.462 /bin/sh: 1: corepack: not found
#11 ERROR: process "/bin/sh -c corepack enable" did not complete successfully: exit code: 127
------
 > [builder 4/6] RUN corepack enable:
0.462 /bin/sh: 1: corepack: not found
------
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH
Dockerfile:5
--------------------
   3 |     WORKDIR /app
   4 |     COPY . .
   5 | >>> RUN corepack enable
   6 |     RUN pnpm install --frozen-lockfile --strict-peer-dependencies
   7 |     RUN pnpm run build
--------------------
failed to solve: process "/bin/sh -c corepack enable" did not complete successfully: exit code: 127
OUT;

        $match = DeployFailureExplainer::match(FailureOutput::select($output), $output);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringStartsWith("The project's Dockerfile runs `corepack` in a stage built FROM node:lts", $match['message']);
        $this->assertStringContainsString('since Node 25', $match['message']);
    }

    /**
     * The same deploy as the engine explains it (2.5.3 on a pa-vm VM): Compose prints only the failed step, so the region is the
     * shell's line and the context has `Dockerfile:5` but no FROM line. The sentence says when the Node.js cause applies.
     */
    public function test_corepack_missing_in_a_compose_build_without_its_from_line_names_the_node_cause_conditionally(): void
    {
        $context = <<<'OUT'
#11 [builder 4/6] RUN corepack enable
#11 0.581 /bin/sh: 1: corepack: not found
#11 ERROR: process "/bin/sh -c corepack enable" did not complete successfully: exit code: 127
 Image project-app Building 
WARNING: current commit information was not captured by the build: git was not found in the system: exec: "git": executable file not found in $PATH

Dockerfile:5

--------------------

   3 |     WORKDIR /app

   4 |     COPY . .

   5 | >>> RUN corepack enable

--------------------

failed to solve: process "/bin/sh -c corepack enable" did not complete successfully: exit code: 127
OUT;

        $region = FailureOutput::select($context);
        $match = DeployFailureExplainer::match($region, $context);

        $this->assertSame('#11 0.581 /bin/sh: 1: corepack: not found', $region);
        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringStartsWith("The project's Dockerfile runs `corepack` in an image that does not have it", $match['message']);
        $this->assertStringContainsString('If that stage is built FROM a Node.js image', $match['message']);
        $this->assertStringContainsString('`RUN npm install -g corepack` before `corepack enable`', $match['message']);
        $this->assertStringNotContainsString('panelalpha.yaml', $match['message']);
    }

    /**
     * github.com/vmdiff/vmdiff-prototype, Engine 2.5.3 (same group, fingerprint 871cd9cc): a `frontend` stage FROM
     * node:lts-alpine next to a Python stage. Alpine's busybox words the miss `/bin/sh: line 0: yarn: not found`, and the
     * stage's floating Alpine tag has to be named as one that moved to Node 26.
     */
    public function test_yarn_missing_in_an_alpine_node_stage_is_explained_from_busybox_wording(): void
    {
        $output = <<<'OUT'
#5 [stage-1 1/9] FROM docker.io/library/python:3.8-slim@sha256:0123abcd
#7 [frontend 1/5] FROM docker.io/library/node:lts-alpine@sha256:4567ef01
#7 DONE 3.1s
#10 [frontend 4/5] RUN yarn install --production
#10 0.533 /bin/sh: line 0: yarn: not found
#10 ERROR: process "/bin/sh -c yarn install --production" did not complete successfully: exit code: 127
------
 > [frontend 4/5] RUN yarn install --production:
0.533 /bin/sh: line 0: yarn: not found
------
Dockerfile:5
--------------------
   5 | >>> RUN yarn install --production
--------------------
failed to solve: process "/bin/sh -c yarn install --production" did not complete successfully: exit code: 127
OUT;

        $match = DeployFailureExplainer::match(FailureOutput::select($output), $output);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringStartsWith("The project's Dockerfile runs `yarn` in a stage built FROM node:lts-alpine", $match['message']);
        $this->assertStringContainsString('no longer ship yarn since Node 26, and the `lts-alpine` tag now points at such a release', $match['message']);
        $this->assertStringNotContainsString('panelalpha.yaml', $match['message']);
    }

    /**
     * github.com/qfdk/EasyDockerWeb, Engine 2.5.3 (same group, fingerprint 653d9e98): a single unnamed stage FROM
     * node:lts-alpine runs `apk add … && corepack enable`. The step header carries no stage name (`[4/7]`).
     */
    public function test_corepack_missing_in_an_unnamed_alpine_stage_names_its_from_line(): void
    {
        $output = <<<'OUT'
#5 [1/7] FROM docker.io/library/node:lts-alpine@sha256:0123abcd
#5 DONE 1.8s
#8 [4/7] RUN apk add --no-cache bash tzdata docker-cli &&     corepack enable
#8 1.086 (7/7) Installing tzdata (2026f-r0)
#8 1.206 /bin/sh: line 0: corepack: not found
#8 ERROR: process "/bin/sh -c apk add --no-cache bash tzdata docker-cli &&     corepack enable" did not complete successfully: exit code: 127
------
 > [4/7] RUN apk add --no-cache bash tzdata docker-cli &&     corepack enable:
1.206 /bin/sh: line 0: corepack: not found
------
Dockerfile:9
--------------------
   9 | >>> RUN apk add --no-cache bash tzdata docker-cli && \
--------------------
failed to solve: process "/bin/sh -c apk add --no-cache bash tzdata docker-cli &&     corepack enable" did not complete successfully: exit code: 127
OUT;

        $match = DeployFailureExplainer::match(FailureOutput::select($output), $output);

        $this->assertSame('build-command-missing', $match['rule'] ?? null);
        $this->assertStringStartsWith("The project's Dockerfile runs `corepack` in a stage built FROM node:lts-alpine", $match['message']);
        $this->assertStringContainsString('since Node 25', $match['message']);
        $this->assertStringContainsString('`RUN npm install -g corepack` before `corepack enable`', $match['message']);
    }
}
