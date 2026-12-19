<?php

namespace Tests\Integration\System;

use App\Jobs\RebuildDomainConfigs;
use App\Models\IpAssigned;
use App\Models\IpSubnet;
use App\Models\User;
use App\System\Network;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeIpHost;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A deleted project's addresses leave the host interface as an unassign's do: a dedicated one left there answers for
 * no project while the address list shows it free.
 */
class ProjectDeleteReleasesIpAddressesTest extends TestCase
{
    use InMemoryDatabase;

    private FakeIpHost $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        foreach (['defaultIpv4Route', 'defaultIpv6Route'] as $property) {
            (new \ReflectionProperty(Network::class, $property))->setValue(null, null);
        }
        $this->host = new FakeIpHost;
        $this->app->instance(\App\System::class, $this->host);
    }

    public function test_a_dedicated_address_comes_off_the_interface_with_its_project(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $user = $this->holding('alice', $subnet, TestNetwork::public3(2));

        $this->host->project($user)->deleteAccountRow($user);

        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertNotContains(TestNetwork::public3(2).'/29', $this->host->interface);
    }

    public function test_a_dedicated_ipv6_address_comes_off_the_interface_with_its_project(): void
    {
        $subnet = IpSubnet::create(['ip' => '2001:db8::', 'mask' => 64, 'family' => 6, 'is_shared' => 0]);
        $user = $this->holding('alice', $subnet, '2001:db8::5');

        $this->host->project($user)->deleteAccountRow($user);

        $this->assertNotContains('2001:db8::5/64', $this->host->interface);
    }

    public function test_the_address_comes_off_once_the_webserver_no_longer_listens_on_it(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $user = $this->holding('alice', $subnet, TestNetwork::public3(2));

        $this->host->project($user)->deleteAccountRow($user);

        $rebuild = array_search('rebuild', $this->host->commands, true);
        $removal = $this->indexOfRemoval(TestNetwork::public3(2).'/29');
        $this->assertNotFalse($rebuild);
        $this->assertNotNull($removal, 'the address is taken off');
        $this->assertGreaterThan($rebuild, $removal);
    }

    public function test_a_shared_address_another_project_still_holds_stays_on_the_interface(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 1]);
        $alice = $this->holding('alice', $subnet, TestNetwork::public3(2));
        $this->holding('bob', $subnet, TestNetwork::public3(2));

        $this->host->project($alice)->deleteAccountRow($alice);

        $this->assertContains(TestNetwork::public3(2).'/29', $this->host->interface);
        $this->assertSame(1, IpAssigned::query()->count());
    }

    public function test_the_last_holder_of_a_shared_address_takes_it_off_the_interface(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 1]);
        $alice = $this->holding('alice', $subnet, TestNetwork::public3(2));
        $bob = $this->holding('bob', $subnet, TestNetwork::public3(2));

        $this->host->project($alice)->deleteAccountRow($alice);
        $this->host->project($bob)->deleteAccountRow($bob);

        $this->assertNotContains(TestNetwork::public3(2).'/29', $this->host->interface);
    }

    public function test_a_suspended_project_releases_its_address_too(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $user = $this->holding('alice', $subnet, TestNetwork::public3(2), 'suspended');

        $this->host->project($user)->deleteAccountRow($user);

        $this->assertNotContains(TestNetwork::public3(2).'/29', $this->host->interface);
    }

    public function test_an_address_the_host_carried_before_the_engine_stays_on_the_interface(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $user = $this->holding('alice', $subnet, TestNetwork::public3(2), addedByEngine: false);

        $this->host->project($user)->deleteAccountRow($user);

        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertContains(TestNetwork::public3(2).'/29', $this->host->interface);
    }

    public function test_the_address_stays_while_a_failed_rebuild_leaves_the_config_binding_it(): void
    {
        $subnet = IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        $user = $this->holding('alice', $subnet, TestNetwork::public3(2));
        $this->host->rebuildFails = true;
        Queue::fake();

        $this->assertFalse($this->host->project($user)->deleteAccountRow($user));

        $this->assertContains(TestNetwork::public3(2).'/29', $this->host->interface);
        Queue::assertPushed(RebuildDomainConfigs::class);
    }

    private function holding(string $username, IpSubnet $subnet, string $address, string $status = 'active', bool $addedByEngine = true): User
    {
        /** @var User $user */
        $user = User::make(['username' => $username, 'domain' => "{$username}.example.test", 'status' => $status, 'details' => []]);
        $user->save();
        IpAssigned::create(['user_id' => $user->id, 'ip_subnet_id' => $subnet->id, 'ip_address' => $address, 'added_to_host' => $addedByEngine]);
        $cidr = "{$address}/{$subnet->mask}";
        if (! in_array($cidr, $this->host->interface, true)) {
            $this->host->interface[] = $cidr;
        }

        return $user;
    }

    private function indexOfRemoval(string $cidr): ?int
    {
        foreach ($this->host->commands as $i => $command) {
            if (is_array($command) && array_slice($command, 0, 4) === ['ip', 'addr', 'del', $cidr]) {
                return $i;
            }
        }

        return null;
    }
}
