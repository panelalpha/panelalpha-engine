<?php

namespace Tests\Unit\System\Project\Dind;

use App\System\Project\Dind\AppLauncher;
use PHPUnit\Framework\TestCase;

/**
 * The scheme the routed port answered over, read from the health probe: sapphire answers
 * https only on 8073, which the site must proxy to over https or every visitor gets a 502.
 */
class AppLauncherProbedSchemeTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function probed(): array
    {
        return [
            ['port' => 8073, 'scheme' => 'https', 'status' => 'ok', 'http_code' => 200],
            ['port' => 9000, 'scheme' => 'http', 'status' => 'ok', 'http_code' => 200],
            ['port' => 9001, 'scheme' => null, 'status' => 'error', 'http_code' => null],
        ];
    }

    public function test_the_scheme_of_the_routed_port_is_read(): void
    {
        $this->assertSame('https', AppLauncher::probedPortScheme(8073, self::probed()));
        $this->assertSame('http', AppLauncher::probedPortScheme(9000, self::probed()));
    }

    /** A port that did not answer, and one that was never probed, say nothing about a scheme. */
    public function test_a_silent_or_unprobed_port_says_nothing(): void
    {
        $this->assertNull(AppLauncher::probedPortScheme(9001, self::probed()));
        $this->assertNull(AppLauncher::probedPortScheme(1234, self::probed()));
        $this->assertNull(AppLauncher::probedPortScheme(8073, []));
    }
}
