<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\IpAssigned;
use App\Models\IpSubnet;
use App\Models\User;
use App\System;
use App\System\Network;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\HostCommand;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * An address assigned to a system project, the panel's own among them, would take the panel offline at its own address:
 * the call is refused before anything is stored or touches the host.
 */
class IpAssignSystemProjectTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        foreach (['defaultIpv4Route', 'defaultIpv6Route'] as $cached) {
            (new \ReflectionProperty(Network::class, $cached))->setValue(null, null);
        }
    }

    protected function tearDown(): void
    {
        foreach (['ip_assigned', 'ip_subnets', 'domains', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_a_system_project_is_refused_an_address_and_the_host_is_not_touched(): void
    {
        $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $system = $this->host();
        $subnet = $this->subnet();

        $response = $this->postJson('/api/ip/assign', ['username' => 'panel', 'ip_subnet_id' => $subnet->id, 'ip_address' => TestNetwork::public3(2)]);

        $response->assertStatus(422);
        $this->assertStringContainsString('system project', (string) $response->json('errors.username.0'));
        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertSame([], $system->commands, 'nothing may run on the host');
    }

    public function test_the_panels_own_project_is_refused_by_id_even_without_the_system_flag(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_PROXY_CA_HOST' => 'panel']);
        $panel = $this->makeUser('panel');
        $system = $this->host();
        $subnet = $this->subnet();

        $response = $this->postJson('/api/ip/assign', ['user_id' => $panel->id, 'ip_subnet_id' => $subnet->id, 'ip_address' => TestNetwork::public3(2)]);

        $response->assertStatus(422);
        $this->assertStringContainsString('system project', (string) $response->json('errors.user_id.0'));
        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertSame([], $system->commands);
    }

    public function test_an_ordinary_project_still_gets_its_address(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_PROXY_CA_HOST' => 'panel']);
        $this->makeUser('panel', [User::DETAIL_SYSTEM => User::SYSTEM_ON]);
        $this->makeUser('alice');
        $this->host([TestNetwork::public3(2).'/29']);
        $subnet = $this->subnet();

        $this->postJson('/api/ip/assign', ['username' => 'alice', 'ip_subnet_id' => $subnet->id, 'ip_address' => TestNetwork::public3(2)])
            ->assertStatus(201);
        $this->assertSame(1, IpAssigned::query()->count());
    }

    private function subnet(): IpSubnet
    {
        return IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
    }

    /**
     * A host whose interface carries $interface; every command is recorded and none is run.
     *
     * @param  list<string>  $interface
     */
    private function host(array $interface = []): System
    {
        $system = new class($interface) extends System
        {
            /** @var list<list<string>> */
            public array $commands = [];

            /** @param  list<string>  $interface */
            public function __construct(private array $interface) {}

            public function rebuildDomains(): bool
            {
                return true;
            }

            public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $cmd = HostCommand::argv($cmd);
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                $this->commands[] = $argv;
                $joined = implode(' ', $argv);

                if (str_contains($joined, 'route show default')) {
                    return FakeProcess::ok('default via '.TestNetwork::private(1)." dev eth0\n");
                }
                if (str_contains($joined, 'addr show')) {
                    return FakeProcess::ok(
                        "2: eth0: <UP>\n    inet ".TestNetwork::private(5)."/24 scope global eth0\n"
                        .implode('', array_map(static fn (string $cidr): string => "    inet {$cidr} scope global eth0\n", $this->interface))
                    );
                }

                return FakeProcess::ok();
            }
        };
        $this->app->instance(System::class, $system);

        return $system;
    }
}
