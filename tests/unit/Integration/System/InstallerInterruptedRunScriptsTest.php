<?php

namespace Tests\Integration\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The installer's guards for a run that is interrupted or started twice pass their own checks. */
class InstallerInterruptedRunScriptsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        yield 'a second run on the host is refused' => ['installer-lock.test.sh'];
        yield 'the panel update starts sysbox and the panel container first' => ['installer-panel-wake.test.sh'];
    }

    #[DataProvider('scripts')]
    public function test_the_script_passes_its_own_checks(string $script): void
    {
        $bash = trim((string) shell_exec('command -v bash'));
        if ($bash === '') {
            $this->markTestSkipped('bash is needed');
        }

        exec(escapeshellarg($bash).' '.escapeshellarg(dirname(__DIR__, 4).'/tests/scripts/'.$script).' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString(' passed, 0 failed', implode("\n", $out));
    }
}
