<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ServiceHardener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A compose `stop_grace_period: 1h` on a service that ignores SIGTERM held a project stop for the engine's whole 600 s
 * and left the app running: the run file bounds the grace, so a stop kills the service in time.
 */
class StopGraceBoundTest extends TestCase
{
    /** @return array<string, array{mixed, string}> */
    public static function overTheBound(): array
    {
        return [
            'an hour' => ['1h', '30s'],
            'two minutes' => ['2m', '30s'],
            'just over' => ['30s1ms', '30s'],
            'whole seconds as a number' => [3600, '30s'],
            'interpolated' => ['${GRACE}', '30s'],
            'malformed' => ['forever', '30s'],
            'negative' => [-5, '30s'],
        ];
    }

    #[DataProvider('overTheBound')]
    public function test_a_grace_period_over_the_bound_or_unreadable_is_the_bound(mixed $given, string $expected): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'busybox', 'stop_grace_period' => $given]);

        $this->assertSame($expected, $service['stop_grace_period']);
    }

    /** @return array<string, array{mixed}> */
    public static function withinTheBound(): array
    {
        return [
            'ten seconds' => ['10s'],
            'the bound itself' => ['30s'],
            'a compound duration' => ['20s500ms'],
            'whole seconds as a number' => [15],
        ];
    }

    #[DataProvider('withinTheBound')]
    public function test_a_grace_period_within_the_bound_is_kept(mixed $given): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'busybox', 'stop_grace_period' => $given]);

        $this->assertSame($given, $service['stop_grace_period']);
    }

    public function test_a_service_without_a_grace_period_gets_none(): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'busybox']);

        $this->assertArrayNotHasKey('stop_grace_period', $service);
    }
}
