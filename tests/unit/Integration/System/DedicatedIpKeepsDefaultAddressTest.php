<?php

namespace Tests\Integration\System;

use App\Models\IpAssigned;
use App\Models\Ipv4NatMap;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Services\Webserver\NginxProxy;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project with an assigned IP keeps answering at the server's address its DNS may still name: the sites keep the
 * engine's default address on 80 and 443 beside the assigned one; another port keeps the project's own addresses only.
 */
class DedicatedIpKeepsDefaultAddressTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'default_ipv6' => '',
            'disable-user-ip-assign' => '',
        ]);
        Ipv4NatMap::setNatModeEnabledOverride(false);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        Ipv4NatMap::clearNatModeEnabledOverride();
        User::clearAssignedIpAddressesOverride();
        parent::tearDown();
    }

    public function test_a_project_with_an_assigned_address_still_answers_on_the_default_one_on_80_and_443(): void
    {
        User::setAssignedIpAddressesOverride([new IpAssigned(['ip_address' => TestNetwork::public3(2)])]);
        $alice = $this->makeUser('alice', ['template' => 'dind']);
        $this->rule(80);
        $this->rule(443);
        $this->rule(8089);

        $vars = $this->dindVars($alice);

        $both = [TestNetwork::public3(2), TestNetwork::DOCUMENTATION_2];
        $this->assertSame($both, $vars['proxy_http']['ips_v4'] ?? null);
        $this->assertSame($both, $vars['proxy_https']['ips_v4'] ?? null);
        $this->assertSame([TestNetwork::public3(2)], $vars['proxy_extra'][0]['ips_v4'] ?? null, 'another port stays on the project\'s own address');
        $this->assertSame($both, $this->siteListenIps($alice)['ipv4'], 'a PHP site\'s 80 and 443 too');
    }

    public function test_a_project_without_an_assigned_address_answers_on_the_default_one_alone(): void
    {
        User::setAssignedIpAddressesOverride([]);
        $alice = $this->makeUser('alice', ['template' => 'dind']);
        $this->rule(443);

        $this->assertSame([TestNetwork::DOCUMENTATION_2], $this->dindVars($alice)['proxy_https']['ips_v4'] ?? null);
        $this->assertSame([TestNetwork::DOCUMENTATION_2], $this->siteListenIps($alice)['ipv4']);
    }

    private function rule(int $port): void
    {
        ProxyRule::query()->create([
            'owner_scope' => 'user', 'username' => 'alice', 'enabled' => true, 'transport' => 'http',
            'listen_ip' => '*', 'listen_port' => $port, 'server_name' => 'alice.test',
            'upstream_host' => 'alice', 'upstream_port' => 8080, 'upstream_protocol' => 'http', 'is_generated' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function dindVars(User $user): array
    {
        return (fn (): array => $this->dindProxyTemplateVars($user, 'alice.test'))->call(new NginxProxy(new System()));
    }

    /** @return array{ipv4: list<string>, ipv6: list<string>} */
    private function siteListenIps(User $user): array
    {
        return (fn (): array => self::siteListenIps($user))->call(new NginxProxy(new System()));
    }
}
