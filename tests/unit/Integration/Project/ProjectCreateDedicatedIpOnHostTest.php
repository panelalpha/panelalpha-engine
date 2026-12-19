<?php

namespace Tests\Integration\Project;

use App\Lib\Project\ProjectCreator;
use App\Models\IpAssigned;
use App\Models\IpSubnet;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Network;
use ReflectionMethod;
use Tests\Support\FakeIpHost;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project created with a dedicated address gets that address on the host interface before its deploy binds its
 * sites to it; the webserver refuses a listen address the host lacks, and the deploy failed on it.
 */
class ProjectCreateDedicatedIpOnHostTest extends TestCase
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
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::public3(1), 'default_ipv6' => '2001:db8::1']);
        IpSubnet::create(['ip' => TestNetwork::public3(0), 'mask' => 29, 'family' => 4, 'is_shared' => 0]);
        IpSubnet::create(['ip' => '2001:db8::', 'mask' => 120, 'family' => 6, 'is_shared' => 0]);
        $this->host = new FakeIpHost;
        $this->app->instance(System::class, $this->host);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_dedicated_ipv4_address_is_put_on_the_host_interface(): void
    {
        $user = $this->makeUser('shop', ['dedicated_ipv4' => true]);

        $this->assignDedicatedIps($user, ['dedicated_ipv4' => true]);

        $this->assertSame([TestNetwork::public3(2)], IpAssigned::query()->where('user_id', $user->id)->pluck('ip_address')->all());
        $this->assertContains(TestNetwork::public3(2).'/29', $this->host->interface);
        $this->assertSame(['ipv4' => [TestNetwork::public3(2)], 'ipv6' => ['2001:db8::1']], $user->getBindIpAddresses());
    }

    public function test_a_dedicated_ipv6_address_is_put_on_the_host_interface(): void
    {
        $user = $this->makeUser('shop', ['dedicated_ipv6' => true]);

        $this->assignDedicatedIps($user, ['dedicated_ipv6' => true]);

        $this->assertSame(['2001:db8::2'], IpAssigned::query()->where('user_id', $user->id)->pluck('ip_address')->all());
        $this->assertContains('2001:db8::2/120', $this->host->interface);
    }

    public function test_an_address_the_host_does_not_take_is_rolled_back_and_the_project_created_without_one(): void
    {
        $this->host->addIgnored = true;
        $user = $this->makeUser('shop', ['dedicated_ipv4' => true]);

        $this->assignDedicatedIps($user, ['dedicated_ipv4' => true]);

        $this->assertSame(0, IpAssigned::query()->count(), 'no row for an address the sites could not bind');
        $this->assertFalse(User::findByUsername('shop')?->getDetails()['dedicated_ipv4']);
        $this->assertSame(['ipv4' => [TestNetwork::public3(1)], 'ipv6' => ['2001:db8::1']], $user->getBindIpAddresses());
    }

    public function test_a_rolled_back_create_takes_its_dedicated_address_off_the_host_again(): void
    {
        $user = $this->makeUser('shop', ['dedicated_ipv4' => true]);
        $this->assignDedicatedIps($user, ['dedicated_ipv4' => true]);
        $this->assertContains(TestNetwork::public3(2).'/29', $this->host->interface);

        $this->host->project($user)->deleteAccountRow($user);

        $this->assertSame(0, IpAssigned::query()->count());
        $this->assertSame([], $this->host->interface);
    }

    /** A secondary address of the host is the host's own: picking it and deleting the project would take it off the host. */
    public function test_an_address_the_host_interface_already_carries_is_not_picked(): void
    {
        $this->host->interface[] = TestNetwork::public3(2).'/32';
        $user = $this->makeUser('shop', ['dedicated_ipv4' => true]);

        $this->assignDedicatedIps($user, ['dedicated_ipv4' => true]);

        $this->assertSame([TestNetwork::public3(3)], IpAssigned::query()->where('user_id', $user->id)->pluck('ip_address')->all());
        $this->host->project($user)->deleteAccountRow($user);
        $this->assertSame([TestNetwork::public3(2).'/32'], $this->host->interface);
    }

    /** @param  array<string, mixed>  $params */
    private function assignDedicatedIps(User $user, array $params): void
    {
        (new ReflectionMethod(ProjectCreator::class, 'assignDedicatedIps'))->invoke(null, $user, $params);
    }
}
