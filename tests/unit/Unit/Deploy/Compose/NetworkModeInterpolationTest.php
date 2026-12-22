<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ServiceHardener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Compose interpolates `network_mode`, so `${NM:-host}` shares the account container's network as plainly as `host`.
 */
class NetworkModeInterpolationTest extends TestCase
{
    /** @return array<string, array{0: string, 1: array<string, list<?string>>}> */
    public static function becomesHost(): array
    {
        return [
            'a default' => ['${NM:-host}', []],
            'a value from .env' => ['$NM', ['NM' => ['host']]],
            'upper case' => ['${NM:-HOST}', []],
            'a value that cannot be told' => ['${HOSTNAME}', []],
        ];
    }

    /** @param  array<string, list<?string>>  $env */
    #[DataProvider('becomesHost')]
    public function test_a_variable_that_becomes_host_is_an_escape(string $mode, array $env): void
    {
        $service = ['image' => 'busybox', 'network_mode' => $mode];

        $this->assertContains('network_mode: host', ServiceHardener::escapesIn($service, $env));
        $this->assertArrayNotHasKey('network_mode', ServiceHardener::withoutEscapes($service, $env));
    }

    /** @param  array<string, list<?string>>  $env */
    #[DataProvider('becomesHost')]
    public function test_a_variable_that_becomes_host_keeps_its_port_published(string $mode, array $env): void
    {
        $service = ['image' => 'acme/app', 'network_mode' => $mode, 'environment' => ['PORT' => '3000']];

        $this->assertTrue(ServiceHardener::publishesWebPort($service, $env));
        $this->assertSame(['3000:3000'], ServiceHardener::harden('app', $service, env: $env)['ports']);
    }

    public function test_another_mode_is_left_alone(): void
    {
        $service = ['image' => 'busybox', 'network_mode' => '${NM:-service:app}'];

        $this->assertNotContains('network_mode: host', ServiceHardener::escapesIn($service, []));
        $this->assertSame('${NM:-service:app}', ServiceHardener::withoutEscapes($service, [])['network_mode']);
        $this->assertFalse(ServiceHardener::publishesWebPort($service + ['environment' => ['PORT' => '3000']], []));
    }
}
