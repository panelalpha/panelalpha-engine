<?php

namespace Tests\Integration\Deploy\Plan;

use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Plan\PlannedPortSource;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Where a plan's port came from, the words a `plan-port` signature groups by. */
class PlannedPortSourceTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function plans(): array
    {
        return [
            'the recipe names it' => [['recipe' => 'sveltekit', 'strategy' => 'sveltekit', 'port' => 3000], PlannedPortSource::DECLARED],
            'the recipe names another' => [['recipe' => 'sveltekit', 'strategy' => 'sveltekit', 'port' => 8080], PlannedPortSource::DEFAULT],
            'the compose file publishes it' => [['recipe' => 'compose', 'strategy' => 'compose', 'port' => 5173], PlannedPortSource::DETECTED],
            'the Dockerfile exposes it' => [['recipe' => null, 'strategy' => 'dockerfile', 'port' => 8000], PlannedPortSource::DECLARED],
            'nothing names one' => [['recipe' => null, 'strategy' => 'static', 'port' => 8080], PlannedPortSource::DEFAULT],
        ];
    }

    /** @param  array<string, mixed>  $plan */
    #[DataProvider('plans')]
    public function test_the_planned_port_is_named_by_what_set_it(array $plan, string $expected): void
    {
        $spec = DeploySpec::fromArray($plan + ['build_path' => DeploySpec::BUILD_HOST, 'serve_mode' => DeploySpec::SERVE_PROCESS]);

        $this->assertNotNull($spec);
        $this->assertSame($expected, PlannedPortSource::of($spec));
    }
}
