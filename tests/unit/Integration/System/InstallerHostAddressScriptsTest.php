<?php

namespace Tests\Integration\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The installer's progress and host-address script tests pass their own checks. */
class InstallerHostAddressScriptsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        yield 'progress never runs backwards with a repository or an image to deploy' => ['installer-progress.test.sh'];
        yield 'the public address is read in one place, with a time limit' => ['installer-public-ipv4.test.sh'];
        yield 'the panel answers on an address that leads here' => ['installer-panel-host-address.test.sh'];
        yield 'a panel URL that does not lead here is named' => ['installer-panel-url-check.test.sh'];
        yield 'the self-signed certificate names the engine\'s address and domain' => ['installer-engine-cert-names.test.sh'];
        yield 'a shell update keeps a run record core reads' => ['installer-shell-update-record.test.sh'];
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
