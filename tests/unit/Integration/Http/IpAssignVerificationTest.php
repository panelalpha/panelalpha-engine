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
 * `POST /ip/assign` answers 200 only when the address is on the host
 * interface, so sites are never rebuilt to listen on an address the host lacks.
 */
class IpAssignVerificationTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        self::forgetCachedDefaultRoutes();
    }

    protected function tearDown(): void
    {
        foreach (['ip_assigned', 'ip_subnets', 'domains', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_a_host_step_that_does_not_take_is_refused_and_rolled_back(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);

        // The interface never gets the address, though the command reports success.
        $this->app->instance(System::class, $this->fakeSystem(interface: [], noDefaultRoute: false));

        $response = $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('does not carry '.TestNetwork::public3(2).'/29', (string) $response->json('errors.ip_address.0'));
        $this->assertSame(0, IpAssigned::query()->count(), 'the assignment is rolled back');
    }

    public function test_a_host_step_that_throws_is_refused_and_rolled_back(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);

        // No default route: the command builder itself throws, as a host with
        // no route to the subnet would.
        $this->app->instance(System::class, $this->fakeSystem(interface: [], noDefaultRoute: true));

        $response = $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Could not add IP address', (string) $response->json('errors.ip_address.0'));
        $this->assertSame(0, IpAssigned::query()->count());
    }

    public function test_an_address_added_before_the_read_back_throws_is_taken_off_the_interface(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $system = $this->fakeSystem(interface: [], noDefaultRoute: false, readBackFails: true);
        $this->app->instance(System::class, $system);

        $response = $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Could not read addresses of interface eth0', (string) $response->json('errors.ip_address.0'));
        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertCount(1, $this->removals($system, TestNetwork::public3(2).'/29'), 'the address the add put there is taken off again');
    }

    public function test_an_address_whose_add_failed_is_left_on_the_interface(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $system = $this->fakeSystem(interface: [], noDefaultRoute: false, readBackFails: true, addFails: true);
        $this->app->instance(System::class, $system);

        $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ])->assertStatus(422);

        $this->assertSame([], $this->removals($system, TestNetwork::public3(2).'/29'), 'an address this call did not add is not its to remove');
    }

    public function test_an_assignment_the_host_actually_took_is_reported(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);

        $this->app->instance(System::class, $this->fakeSystem(interface: [TestNetwork::public3(2).'/29'], noDefaultRoute: false));

        $response = $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.ip_address', TestNetwork::public3(2));
        $this->assertSame(1, IpAssigned::query()->count());
    }

    public function test_an_ipv6_address_in_a_non_canonical_spelling_is_assigned_as_the_kernel_prints_it(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => '2001:db8::', 'mask' => 64, 'family' => 6, 'is_shared' => 0]);

        $this->app->instance(System::class, $this->fakeSystem(interface: ['2001:db8::5/64'], noDefaultRoute: false));

        $response = $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => '2001:DB8:0:0::5',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.ip_address', '2001:db8::5');
        $this->assertSame('2001:db8::5', IpAssigned::query()->value('ip_address'));
    }

    public function test_an_address_the_check_does_not_find_is_taken_off_the_interface(): void
    {
        $user = $this->user('alice');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $system = $this->fakeSystem(interface: [], noDefaultRoute: false);
        $this->app->instance(System::class, $system);

        $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ])->assertStatus(422);

        $this->assertCount(1, $this->removals($system, TestNetwork::public3(2).'/29'), 'the address is taken off the interface');
    }

    public function test_a_project_that_holds_an_address_on_a_shared_subnet_cannot_take_it_again(): void
    {
        // Only the first row of (subnet, address) was compared with the project, so with another project's
        // row first the same project got the address again, and its vhost two `listen` lines nginx refuses.
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 1]);
        $this->app->instance(System::class, $this->fakeSystem(interface: [TestNetwork::public3(2).'/29'], noDefaultRoute: false));
        $assign = fn (User $user) => $this->postJson('/api/ip/assign', [
            'user_id' => $user->id,
            'ip_subnet_id' => $subnet->id,
            'ip_address' => TestNetwork::public3(2),
        ]);

        $assign($alice)->assertStatus(201);
        $assign($bob)->assertStatus(201);
        $again = $assign($bob);

        $again->assertStatus(422);
        $again->assertJsonPath('errors.ip_address.0', 'IP address '.TestNetwork::public3(2).' is already assigned to the user.');
        $this->assertSame(2, IpAssigned::query()->count());
    }

    public function test_an_address_dedicated_through_one_subnet_is_not_dedicated_again_through_an_overlapping_one(): void
    {
        // Uniqueness was looked up per subnet, so a /25 inside a /24 gave the /24's address to a second project.
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $wide = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 24, 'family' => 4, 'is_shared' => 0]);
        $narrow = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 25, 'family' => 4, 'is_shared' => 0]);
        $this->app->instance(System::class, $this->fakeSystem(interface: [TestNetwork::public3(10).'/24', TestNetwork::public3(10).'/25'], noDefaultRoute: false));

        $this->postJson('/api/ip/assign', ['user_id' => $alice->id, 'ip_subnet_id' => $wide->id, 'ip_address' => TestNetwork::public3(10)])
            ->assertStatus(201);
        $this->postJson('/api/ip/assign', ['user_id' => $bob->id, 'ip_subnet_id' => $narrow->id, 'ip_address' => TestNetwork::public3(10)])
            ->assertStatus(422)
            ->assertJsonPath('errors.ip_address.0', 'IP address '.TestNetwork::public3(10)." is not shared and it's already assigned.");
        $this->postJson('/api/ip/assign', ['user_id' => $alice->id, 'ip_subnet_id' => $narrow->id, 'ip_address' => TestNetwork::public3(10)])
            ->assertStatus(422)
            ->assertJsonPath('errors.ip_address.0', 'IP address '.TestNetwork::public3(10).' is already assigned to the user.');
        $this->assertSame(1, IpAssigned::query()->count());
    }

    public function test_a_shared_address_held_through_a_dedicated_subnet_is_not_shared_through_an_overlapping_shared_one(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $dedicated = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 24, 'family' => 4, 'is_shared' => 0]);
        $shared = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 25, 'family' => 4, 'is_shared' => 1]);
        $this->app->instance(System::class, $this->fakeSystem(interface: [TestNetwork::public3(10).'/24', TestNetwork::public3(10).'/25'], noDefaultRoute: false));

        $this->postJson('/api/ip/assign', ['user_id' => $alice->id, 'ip_subnet_id' => $dedicated->id, 'ip_address' => TestNetwork::public3(10)])
            ->assertStatus(201);
        $this->postJson('/api/ip/assign', ['user_id' => $bob->id, 'ip_subnet_id' => $shared->id, 'ip_address' => TestNetwork::public3(10)])
            ->assertStatus(422);
    }

    /** @return list<list<string>> */
    private function removals(System $system, string $cidr): array
    {
        return array_values(array_filter($system->commands, static fn (array $argv): bool => array_slice($argv, 0, 4) === ['ip', 'addr', 'del', $cidr]));
    }

    public function test_addresses_compare_by_value_not_spelling(): void
    {
        $this->assertTrue(Network::sameAddress('2001:db8:0:0::5', '2001:db8::5'));
        $this->assertTrue(Network::sameAddress('2001:DB8::5', '2001:db8::5'));
        $this->assertFalse(Network::sameAddress('2001:db8::5', '2001:db8::6'));
        $this->assertTrue(Network::sameAddress(TestNetwork::public3(2), TestNetwork::public3(2)));
    }

    /** Network caches the host's default route statically; drop it between tests. */
    private static function forgetCachedDefaultRoutes(): void
    {
        foreach (['defaultIpv4Route', 'defaultIpv6Route'] as $property) {
            $ref = new \ReflectionProperty(\App\System\Network::class, $property);
            $ref->setValue(null, null);
        }
    }

    private function user(string $username): User
    {
        /** @var User $user */
        $user = User::make(['username' => $username, 'domain' => $username . '.example.test']);
        $user->save();

        return $user;
    }

    /**
     * @param list<string> $interface addresses the host interface answers with
     */
    private function fakeSystem(array $interface, bool $noDefaultRoute, bool $readBackFails = false, bool $addFails = false): System
    {
        return new class ($interface, $noDefaultRoute, $readBackFails, $addFails) extends System {
            /** @var list<list<string>> */
            public array $commands = [];

            public function __construct(
                private array $interface,
                private bool $noDefaultRoute,
                private bool $readBackFails,
                private bool $addFails,
            ) {
            }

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
                    return $this->noDefaultRoute
                        ? FakeProcess::failed('No default route found for IPv4')
                        : FakeProcess::ok('default via '.TestNetwork::private(1)." dev eth0\n");
                }

                if (str_contains($joined, 'addr add') && $this->addFails) {
                    return FakeProcess::failed('RTNETLINK answers: File exists');
                }

                if (str_contains($joined, 'addr show') && $this->readBackFails) {
                    return FakeProcess::failed('Device "eth0" does not exist.');
                }

                if (str_contains($joined, 'addr show')) {
                    return FakeProcess::ok(
                        "2: eth0: <UP>\n    inet ".TestNetwork::private(5)."/24 scope global eth0\n"
                        . implode('', array_map(fn (string $cidr): string => '    inet' . (str_contains($cidr, ':') ? '6' : '') . " {$cidr} scope global eth0\n", $this->interface))
                    );
                }

                return FakeProcess::ok();
            }
        };
    }
}
