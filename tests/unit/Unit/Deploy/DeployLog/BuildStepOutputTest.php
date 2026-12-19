<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;
use Tests\Support\AstroBuildFailure;
use Tests\Support\BuildStepOutputFixtures;

/**
 * `docker compose up --build` (v5.5.1, measured) writes BuildKit's progress to
 * stdout and only the `failed to solve` summary to stderr, so the failed step's
 * own output (a Rust compile error, a missing go:embed file) is taken from
 * stdout for the rules that match it.
 */
class BuildStepOutputTest extends TestCase
{
    use BuildStepOutputFixtures;

    public function test_a_failed_steps_tail_is_what_it_printed_above_the_failure_boilerplate(): void
    {
        $this->assertSame(
            "> astro build\n"
                . "12:01:33 [content] Syncing content\n"
                . "12:01:33 [build] output: \"static\"\n"
                . "[InvalidComponentArgs] Invalid arguments passed to <Layout> component.\n"
                . "  Location:\n"
                . '    /app/src/pages/index.astro:5:1',
            FailureOutput::failedStepTail(AstroBuildFailure::OUTPUT)
        );
    }

    public function test_output_without_a_failed_step_has_no_tail(): void
    {
        $this->assertSame('', FailureOutput::failedStepTail(self::RUST_STDERR));
        $this->assertSame('', FailureOutput::failedStepTail(''));
    }

    public function test_stderr_alone_is_what_hid_the_cause(): void
    {
        $this->assertSame('build-step-failed', DeployFailureExplainer::match(self::RUST_STDERR)['rule'] ?? null);
        $this->assertSame('build-step-failed', DeployFailureExplainer::match(self::GO_STDERR)['rule'] ?? null);
    }

    public function test_the_failed_step_is_taken_from_stdout_and_nothing_else(): void
    {
        $step = FailureOutput::failedBuildStep(self::RUST_STDOUT);

        $this->assertStringContainsString('#13 251.0 error: could not compile `wastebin`', $step);
        $this->assertStringEndsWith('did not complete successfully: exit code: 101', $step);
        // Another step's line, interleaved, and a cached step before it.
        $this->assertStringNotContainsString('#14', $step);
        $this->assertStringNotContainsString('cargo fetch', $step);
    }

    /** npm 11 prints its reason, then ninety lines of usage: the kept tail alone was all usage. */
    public function test_an_npm_error_block_longer_than_the_kept_lines_keeps_its_head(): void
    {
        $usage = implode('', array_map(static fn (int $i): string => "#7 4.0 npm error   --option-{$i}\n", range(1, 90)));
        $stdout = "#7 [deps 3/3] RUN npm ci\n"
            ."#7 4.0 npm error code EUSAGE\n"
            ."#7 4.0 npm error\n"
            ."#7 4.0 npm error `npm ci` can only install packages when your package.json and package-lock.json or npm-shrinkwrap.json are in sync.\n"
            ."#7 4.0 npm error Missing: left-pad@1.3.0 from lock file\n"
            .$usage
            ."#7 ERROR: process \"/bin/sh -c npm ci\" did not complete successfully: exit code: 1\n";

        $step = FailureOutput::failedBuildStep($stdout);
        $lines = explode("\n", $step);

        $this->assertSame('#7 4.0 npm error code EUSAGE', $lines[0]);
        $this->assertStringNotContainsString('RUN npm ci', $step);
        $this->assertCount(12 + 60, $lines);
        $this->assertStringEndsWith('exit code: 1', $step);
        $this->assertSame('npm-lockfile-out-of-sync', DeployFailureExplainer::match(FailureOutput::select($step))['rule'] ?? null);
    }

    public function test_a_long_step_that_is_not_one_npm_error_block_keeps_only_its_tail(): void
    {
        $stdout = "#7 4.0 npm error code E404\n"
            .implode('', array_map(static fn (int $i): string => "#7 4.1 compiling unit {$i}\n", range(1, 80)))
            ."#7 ERROR: process \"/bin/sh -c make\" did not complete successfully: exit code: 2\n";

        $step = FailureOutput::failedBuildStep($stdout);

        $this->assertStringNotContainsString('E404', $step);
        $this->assertCount(60, explode("\n", $step));
    }

    public function test_no_failed_step_means_nothing_to_add(): void
    {
        $this->assertSame('', FailureOutput::failedBuildStep("#5 [1/2] FROM alpine\n#5 CACHED\n"));
        $this->assertSame('', FailureOutput::failedBuildStep(''));
    }

    /** A packaging Containerfile that COPYs what CI built. Stderr alone names it. */
    public function test_a_copy_of_a_path_the_checkout_lacks_is_named(): void
    {
        $stderr = "Containerfile:27\n"
            . "  27 | >>> COPY target .\n"
            . 'failed to solve: failed to compute cache key: failed to calculate checksum of ref '
            . 'k69cpoan246zpd26r51tmh3k0::t8rw2ynexstsycupm9sax48aw: "/target": not found';

        $match = DeployFailureExplainer::match($stderr);

        $this->assertSame('build-context-missing', $match['rule'] ?? null);
        $this->assertStringContainsString('`target`', $match['message'] ?? '');
    }

    /** A cgo-only dependency under a build with cgo off. */
    public function test_a_cgo_only_package_is_named(): void
    {
        $output = "package github.com/mynaparrot/plugnmeet-server\n"
            . "\timports github.com/livekit/server-sdk-go/v2/pkg/media\n"
            . "\timports github.com/livekit/media-sdk/opus: build constraints exclude all Go files in "
            . '/var/cache/pa-js/go/mod/github.com/livekit/media-sdk@v0.0.0-20260605212526-4c11a51d3c97/opus';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('go-cgo-required', $match['rule'] ?? null);
        $this->assertStringContainsString('`github.com/livekit/media-sdk/opus`', $match['message'] ?? '');
        // It says what to do instead of pointing back at the log it was read from.
        $this->assertStringContainsString('CGO_ENABLED=1', $match['message'] ?? '');
        $this->assertStringNotContainsString('full output is in the deploy log', $match['message'] ?? '');
    }

    /** The package asked for is excluded by its own tag; cgo is not the reason. */
    public function test_an_excluded_own_package_is_not_blamed_on_cgo(): void
    {
        $output = "ERROR: Unable to open log: Permission denied\n"
            . 'package example.com/vf328: build constraints exclude all Go files in /app';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('go-package-excluded', $match['rule'] ?? null);
        $this->assertStringContainsString('`example.com/vf328`', $match['message'] ?? '');
        $this->assertStringNotContainsString('cgo', $match['message'] ?? '');
    }

    /**
     * The host compile's own output, measured on go 1.22 and 1.25: a cgo-only
     * dependency is named on a line of its own, with no `imports` in front
     * (ongrid via fastembed-go).
     * The rule required `imports`, so the deploy reported the bare line.
     */
    public function test_a_cgo_only_dependency_without_the_imports_prefix_is_named(): void
    {
        $output = "Fetching base image golang:1.25-alpine\n"
            . "Pulled base image golang:1.25-alpine\n"
            . "Compiling application on host\n"
            . "Host build image: golang:1.25-alpine\n"
            . "ERROR: Unable to open log: Permission denied\n"
            . 'github.com/yalue/onnxruntime_go: build constraints exclude all Go files in '
            . '/var/cache/pa-js/go/mod/github.com/yalue/onnxruntime_go@v1.7.0';

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('go-cgo-required', $match['rule'] ?? null);
        $this->assertStringContainsString('`github.com/yalue/onnxruntime_go`', $match['message'] ?? '');
        $this->assertStringContainsString('cgo', $match['message'] ?? '');
    }
}
