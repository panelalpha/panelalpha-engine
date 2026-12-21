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

    public function test_another_mode_is_left_alone(): void
    {
        $service = ['image' => 'busybox', 'network_mode' => '${NM:-service:app}'];

        $this->assertNotContains('network_mode: host', ServiceHardener::escapesIn($service, []));
        $this->assertSame('${NM:-service:app}', ServiceHardener::withoutEscapes($service, [])['network_mode']);
    }
}
