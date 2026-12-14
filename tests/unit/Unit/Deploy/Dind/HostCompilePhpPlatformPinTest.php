<?php

namespace Tests\Unit\Deploy\Dind;

use PHPUnit\Framework\TestCase;
use Tests\Support\HostCompilePhpPlatformPinFixtures;

/**
 * Both host Composer passes resolve for the engine's chosen PHP minor, not the project's own `config.platform`
 * (YOURLS pins 8.1.0 beside `require.php ^8.4`; htmly pins 7.2). The real `runPhpBuild()` runs end to end, so the
 * guard that keeps a build inside ~/project is exercised too.
 */
class HostCompilePhpPlatformPinTest extends TestCase
{
    use HostCompilePhpPlatformPinFixtures;

    /**
     * A manifest with no dependency step has nothing for a pin to precede, and
     * runPhpBuild() runs nothing at all -- the pin must not create a build that
     * did not exist.
     */
    public function test_an_empty_dependency_step_runs_nothing_at_all(): void
    {
        $this->assertNull($this->build(
            ['composer.json' => '{"require":{"php":"^8.4"}}'],
            ['install_command' => '', 'build_command' => ''],
            '',
            false
        ));
    }
}
