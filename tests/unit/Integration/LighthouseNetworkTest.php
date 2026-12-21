<?php

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Chrome in the lighthouse container loads pages tenants write, and a public name may resolve to any address: it is on
 * a network of its own, where none of the engine's services is.
 */
class LighthouseNetworkTest extends TestCase
{
    public function test_lighthouse_is_on_a_network_of_its_own(): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 3).'/docker-compose.yml');

        $this->assertSame(['lighthouse'], $compose['services']['lighthouse']['networks']);
        $this->assertSame('pash-lighthouse', $compose['networks']['lighthouse']['name']);
        $this->assertArrayNotHasKey('external', $compose['networks']['lighthouse']);
    }

    public function test_no_other_service_joins_it(): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 3).'/docker-compose.yml');

        foreach ($compose['services'] as $name => $service) {
            if ($name === 'lighthouse') {
                continue;
            }
            $networks = $service['networks'] ?? [];
            $this->assertNotContains('lighthouse', array_is_list($networks) ? $networks : array_keys($networks), $name);
        }
    }
}
