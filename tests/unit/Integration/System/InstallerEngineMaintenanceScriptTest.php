<?php

namespace Tests\Integration\System;

use PHPUnit\Framework\TestCase;

/** tests/scripts/installer-engine-maintenance.test.sh: an update answers 503 while it replaces the code, not a PHP fatal. */
class InstallerEngineMaintenanceScriptTest extends TestCase
{
    public function test_the_script_passes_its_own_checks(): void
    {
        $bash = trim((string) shell_exec('command -v bash'));
        if ($bash === '') {
            $this->markTestSkipped('bash is needed');
        }

        exec(escapeshellarg($bash) . ' ' . escapeshellarg(dirname(__DIR__, 4) . '/tests/scripts/installer-engine-maintenance.test.sh') . ' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString(' passed, 0 failed', implode("\n", $out));
    }
}
