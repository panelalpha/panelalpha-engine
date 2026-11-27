<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;

/**
 * What a failed Railpack build said about why, for the deploy's error: npm's `E404` and the package it could not find,
 * not the sentence that a build step exited 1.
 */
class FailureOutputCauseLinesTest extends TestCase
{
    private const NPM_E404 = <<<'OUT'
        #8 [install 2/2] RUN npm install
        #8 0.912 npm error code E404
        #8 0.913 npm error 404 Not Found - GET https://registry.npmjs.org/pa-missing - Not found
        #8 0.913 npm error 404
        #8 0.913 npm error 404  'pa-missing@^1.0.0' is not in this registry.
        #8 0.913 npm error 404 Note that you can also install from a
        #8 ERROR: process "sh -c npm install" did not complete successfully: exit code: 1
        ------
         > [install 2/2] RUN npm install:
        0.913 npm error 404 Note that you can also install from a
        ------
        ERROR: failed to build: failed to solve: process "sh -c npm install" did not complete successfully: exit code: 1
        OUT;

    public function test_the_cause_is_quoted_without_buildkits_prefixes_and_stops_short_of_the_step_failure(): void
    {
        $this->assertSame(
            "npm error code E404\n"
                ."npm error 404 Not Found - GET https://registry.npmjs.org/pa-missing - Not found\n"
                ."npm error 404\n"
                ."npm error 404  'pa-missing@^1.0.0' is not in this registry.",
            FailureOutput::causeLines(self::NPM_E404)
        );
    }

    public function test_output_announcing_no_cause_is_quoted_from_its_end(): void
    {
        $output = "Railpack 0.2.2\nDetected Node\nUsing npm package manager\nInstalling\nResolving\nNo start command was found\n";

        $this->assertSame("Using npm package manager\nInstalling\nResolving\nNo start command was found", FailureOutput::causeLines($output));
    }

    public function test_a_step_that_failed_without_printing_anything_has_no_cause_to_quote(): void
    {
        $output = "#8 [install 2/2] RUN npm ci\n#8 ERROR: process \"sh -c npm ci\" did not complete successfully: exit code: 1\n";

        $this->assertSame('', FailureOutput::causeLines($output));
    }
}
