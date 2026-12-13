<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\IpSubnet;
use App\System;
use App\System\Network;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\HostCommand;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * No site can be served from the limited broadcast or the this-network address: a subnet inside a range no site can use
 * is refused before a route is added.
 */
class IpUnusableSubnetTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        foreach (['defaultIpv4Route', 'defaultIpv6Route'] as $property) {
            (new \ReflectionProperty(Network::class, $property))->setValue(null, null);
        }
    }

    public function test_the_broadcast_and_this_network_addresses_are_refused_and_no_route_is_added(): void
    {
        foreach ([TestNetwork::BROADCAST, TestNetwork::ANY, TestNetwork::THIS_NETWORK, TestNetwork::MULTICAST, TestNetwork::FUTURE_USE] as $ip) {
            $host = $this->host([$ip.'/32']);

            $response = $this->postJson('/api/ip/subnets', ['ip' => $ip, 'mask' => 32]);

            $response->assertStatus(422);
            $this->assertStringContainsString('no site can be served from it', (string) $response->json('errors.ip.0'), $ip);
            $this->assertSame([], array_filter($host->commands, static fn (array $argv): bool => in_array('add', $argv, true)), $ip);
        }
        $this->assertSame(0, IpSubnet::query()->count());
    }

    public function test_ipv6_loopback_and_multicast_are_refused(): void
    {
        foreach (['::1', 'ff02::1'] as $ip) {
            $this->host([$ip.'/128'], ipv6: true);

            $this->postJson('/api/ip/subnets', ['ip' => $ip, 'mask' => 128])->assertStatus(422);
        }
        $this->assertSame(0, IpSubnet::query()->count());
    }

    public function test_an_ordinary_subnet_is_still_routed(): void
    {
        $this->host([TestNetwork::public3(0).'/29']);

        $this->postJson('/api/ip/subnets', ['ip' => TestNetwork::public3(0), 'mask' => 29])->assertStatus(201);
    }

    /**
     * A host off every network named here, that routes each prefix in $routed.
     *
     * @param  list<string>  $routed
     */
    private function host(array $routed, bool $ipv6 = false): System
    {
        $host = new class($routed, $ipv6) extends System
        {
            /** @var list<list<string>> */
            public array $commands = [];

            /** @param  list<string>  $routed */
            public function __construct(private array $routed, private bool $ipv6) {}

            public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $cmd = HostCommand::argv($cmd);
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                $this->commands[] = $argv;
                $joined = implode(' ', $argv);

                return match (true) {
                    $joined === 'ip route show default' => FakeProcess::ok('default via '.TestNetwork::private(1)." dev eth0\n"),
                    $joined === 'ip -4 addr show' => FakeProcess::ok('    inet '.TestNetwork::private(25)."/24 scope global eth0\n"),
                    $joined === 'ip -6 route show default' => FakeProcess::ok($this->ipv6 ? "default via fe80::1 dev eth0\n" : ''),
                    str_contains($joined, 'route show') => FakeProcess::ok(in_array(end($argv), $this->routed, true) ? end($argv)." via gw dev eth0\n" : ''),
                    default => FakeProcess::ok(),
                };
            }
        };
        $this->app->instance(System::class, $host);

        return $host;
    }
}
