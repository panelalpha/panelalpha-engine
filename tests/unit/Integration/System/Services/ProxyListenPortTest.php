<?php

namespace Tests\Integration\System\Services;

use App\Models\ProxyRule;
use App\System;
use App\System\Services\Webserver\ProxyListenPort;
use App\System\Services\Webserver\ProxyRuleDuplicate;
use Tests\Support\HostCommand;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A proxy rule on a port something else on the host binds keeps every later
 * reload from applying, and the next sites-http restart from starting.
 */
class ProxyListenPortTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    /** Real `ss -Hln -t` lines from an engine host. */
    private static function tcp(): string
    {
        $any = TestNetwork::ANY;
        $dnsProxy = TestNetwork::ENGINE_DNS_PROXY;
        $stub = TestNetwork::RESOLVED_STUB;
        $loopback = TestNetwork::LOOPBACK;
        $lan = TestNetwork::private(6);

        return <<<SS
LISTEN 0      4096    {$dnsProxy}:53         {$any}:*
LISTEN 0      4096     {$stub}%lo:53         {$any}:*
LISTEN 0      4096           {$any}:2011       {$any}:*
LISTEN 0      80        {$loopback}:3306       {$any}:*
LISTEN 0      511            {$lan}:9000       {$any}:*
LISTEN 0      4096             [::]:8443          [::]:*
LISTEN 0      4096                *:9100             *:*
LISTEN 0      511            {$any}:8081       {$any}:*
SS;
    }

    private static function udp(): string
    {
        $any = TestNetwork::ANY;
        $dnsProxy = TestNetwork::ENGINE_DNS_PROXY;

        return <<<SS
UNCONN 0      0       {$dnsProxy}:53         {$any}:*
UNCONN 0      0     [fe80::1%eth0]:546           [::]:*
SS;
    }

    public function test_the_webservers_ports_are_for_http_rules_only(): void
    {
        $ports = $this->ports();
        foreach ([80, 443] as $port) {
            $this->assertNull($ports->refusal('http', '*', $port));
            $this->assertSame("Port {$port} is the webserver's own; only an http rule can listen on it.", $ports->refusal('tcp', '*', $port));
            $this->assertNotNull($ports->refusal('udp', TestNetwork::private(5), $port));
        }
    }

    public function test_the_engines_own_ports_are_refused_whatever_listens(): void
    {
        $ports = $this->ports(tcp: '', udp: '');
        foreach ([22, 21, 2011, 2222, 30000, 30009] as $port) {
            foreach (['http', 'tcp', 'udp'] as $transport) {
                $this->assertSame("Port {$port} is reserved by the engine.", $ports->refusal($transport, '*', $port), "{$transport} {$port}");
            }
        }
    }

    public function test_a_port_bound_on_the_host_is_refused(): void
    {
        $ports = $this->ports();

        $this->assertSame('Port 3306 is already in use on this host.', $ports->refusal('tcp', '*', 3306));
        $this->assertSame('Port 9100 is already in use on this host.', $ports->refusal('http', '*', 9100));
        $this->assertSame('Port 53 is already in use on this host.', $ports->refusal('udp', '*', 53));
        $this->assertNull($ports->refusal('tcp', '*', 25212));
    }

    public function test_tcp_and_udp_are_separate_ports(): void
    {
        $ports = $this->ports();

        $this->assertNull($ports->refusal('udp', '*', 3306));
        $this->assertNull($ports->refusal('tcp', '*', 546));
    }

    public function test_an_address_collides_with_itself_and_the_wildcard_only(): void
    {
        $ports = $this->ports();

        // Port 9000 is bound on the LAN address.
        $this->assertNotNull($ports->refusal('tcp', TestNetwork::private(6), 9000));
        $this->assertNotNull($ports->refusal('tcp', '*', 9000));
        $this->assertNull($ports->refusal('tcp', TestNetwork::private(5), 9000));
        // [::]:8443 and *:9100 take every address.
        $this->assertNotNull($ports->refusal('tcp', TestNetwork::private(5), 8443));
        $this->assertNotNull($ports->refusal('tcp', '2a01:4f8::1', 9100));
        // An interface suffix is not part of the address.
        $this->assertNotNull($ports->refusal('udp', 'fe80::1', 546));
        $this->assertNull($ports->refusal('udp', TestNetwork::private(5), 53));
    }

    public function test_a_port_another_http_rule_holds_is_shared_by_http_rules_only(): void
    {
        // 8081 is bound on the host: by nginx, for this rule.
        $held = $this->rule('http', 8081);
        $ports = $this->ports();

        $this->assertNull($ports->refusal('http', '*', 8081));
        $this->assertSame("Port 8081 is already used by proxy rule {$held->id} (http).", $ports->refusal('tcp', '*', 8081));
        $this->assertNull($ports->refusal('udp', '*', 8081));
    }

    public function test_a_port_a_stream_rule_holds_is_shared_by_rules_of_its_kind(): void
    {
        $held = $this->rule('tcp', 25212);
        $ports = $this->ports(tcp: 'LISTEN 0 511 '.TestNetwork::ANY.':25212 '.TestNetwork::ANY.':*');

        $this->assertNull($ports->refusal('tcp', '*', 25212));
        $this->assertSame("Port 25212 is already used by proxy rule {$held->id} (tcp).", $ports->refusal('http', '*', 25212));
    }

    public function test_a_disabled_rule_holds_nothing(): void
    {
        $this->rule('http', 8081, enabled: false);

        // Whatever binds 8081 now is not nginx serving that rule.
        $this->assertSame('Port 8081 is already in use on this host.', $this->ports()->refusal('http', '*', 8081));
    }

    public function test_switching_on_an_http_rule_beside_a_live_one_on_its_name_and_port_is_refused(): void
    {
        $this->rule('http', 80);
        $parked = $this->rule('http', 80, enabled: false);

        $this->assertSame(ProxyRuleDuplicate::MESSAGE, $this->ports()->switchOnRefusal($parked));
    }

    public function test_switching_on_the_only_http_rule_on_its_name_and_port_is_allowed(): void
    {
        $parked = $this->rule('http', 80, enabled: false);

        $this->assertNull($this->ports()->switchOnRefusal($parked));
    }

    /** stream.conf renders no server name, so nginx would serve only one of the two. */
    public function test_switching_on_a_stream_rule_beside_its_live_twin_is_refused(): void
    {
        foreach (['tcp' => 25212, 'udp' => 25213] as $transport => $port) {
            $this->rule($transport, $port);
            $parked = $this->rule($transport, $port, enabled: false);

            $this->assertSame(ProxyRuleDuplicate::MESSAGE, $this->ports()->switchOnRefusal($parked), $transport);
        }
    }

    public function test_switching_on_a_stream_rule_on_another_address_or_transport_of_a_live_port_is_allowed(): void
    {
        $this->rule('tcp', 25212, listenIp: TestNetwork::private(6));
        $otherAddress = $this->rule('tcp', 25212, enabled: false, listenIp: TestNetwork::private(5));
        $otherTransport = $this->rule('udp', 25212, enabled: false);

        $this->assertNull($this->ports(tcp: '', udp: '')->switchOnRefusal($otherAddress));
        $this->assertNull($this->ports(tcp: '', udp: '')->switchOnRefusal($otherTransport));
    }

    /**
     * A port nginx-proxy binds on every address beside one it binds on named addresses fails every reload with
     * EADDRINUSE while either socket is open.
     */
    public function test_a_rule_on_every_address_and_one_on_named_addresses_cannot_share_a_port(): void
    {
        $ports = $this->ports(tcp: '', udp: '');
        foreach (['http' => 18456, 'tcp' => 25212, 'udp' => 25213] as $transport => $port) {
            $everyAddress = $this->rule($transport, $port);
            $named = $this->rule($transport, $port + 100, listenIp: TestNetwork::private(5));

            $this->assertStringStartsWith("Port {$port} is already used by proxy rule {$everyAddress->id} on every address;", (string) $ports->refusal($transport, TestNetwork::private(5), $port), $transport);
            $this->assertStringStartsWith('Port '.($port + 100)." is already used by proxy rule {$named->id} on named addresses;", (string) $ports->refusal($transport, '*', $port + 100), $transport);
            $this->assertNull($ports->refusal($transport, TestNetwork::private(6), $port + 100), $transport);
        }
    }

    /** A `*` rule named after a project's domain is rendered into the domain's vhost, on the account's addresses. */
    public function test_a_catch_all_http_rule_is_refused_on_the_port_a_domain_rule_holds(): void
    {
        $this->makeMainDomain($this->makeUser('shop', ['template' => 'dind']), 'shop.example.test');
        $domainRule = $this->rule('http', 18456, serverName: 'shop.example.test');
        $parked = $this->rule('http', 18456, enabled: false, serverName: '_');
        $ports = $this->ports(tcp: '', udp: '');

        $this->assertStringStartsWith("Port 18456 is already used by proxy rule {$domainRule->id} on named addresses;", (string) $ports->refusal('http', '*', 18456, '_'));
        $this->assertNotNull($ports->refusal('http', '*', 18456));
        $this->assertNotNull($ports->switchOnRefusal($parked));
        $this->assertNull($ports->refusal('http', '*', 18456, 'SHOP.example.test'));
    }

    public function test_switching_on_a_rule_takes_its_port_again(): void
    {
        $parked = $this->rule('tcp', 2011, enabled: false);

        $this->assertSame('Port 2011 is reserved by the engine.', $this->ports()->switchOnRefusal($parked));
    }

    public function test_a_listing_that_cannot_be_read_refuses_nothing(): void
    {
        $system = new class extends System {
            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);
                throw new \RuntimeException('nsenter: permission denied');
            }
        };

        $this->assertNull((new ProxyListenPort($system))->refusal('tcp', '*', 3306));
        $this->assertNotNull((new ProxyListenPort($system))->refusal('tcp', '*', 2011));
    }

    public function test_the_listing_is_parsed_to_address_and_port(): void
    {
        $this->assertSame(
            [[TestNetwork::ENGINE_DNS_PROXY, 53], [TestNetwork::RESOLVED_STUB, 53], [TestNetwork::ANY, 2011], [TestNetwork::LOOPBACK, 3306], [TestNetwork::private(6), 9000], ['::', 8443], ['*', 9100], [TestNetwork::ANY, 8081]],
            ProxyListenPort::listening(self::tcp())
        );
        $this->assertSame([[TestNetwork::ENGINE_DNS_PROXY, 53], ['fe80::1', 546]], ProxyListenPort::listening(self::udp()));
        $this->assertSame([], ProxyListenPort::listening(''));
    }

    private function ports(?string $tcp = null, ?string $udp = null): ProxyListenPort
    {
        $system = new class ($tcp ?? self::tcp(), $udp ?? self::udp()) extends System {
            public function __construct(private string $tcp, private string $udp)
            {
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);
                $cmd = (array) $cmd;
                TestCase::assertSame(['ss', '-Hln'], array_slice($cmd, 0, 2));

                return end($cmd) === '-u' ? $this->udp : $this->tcp;
            }
        };

        return new ProxyListenPort($system);
    }

    private function rule(string $transport, int $port, bool $enabled = true, string $listenIp = '*', ?string $serverName = null): ProxyRule
    {
        return ProxyRule::query()->create([
            'owner_scope' => 'system',
            'transport' => $transport,
            'listen_ip' => $listenIp,
            'listen_port' => $port,
            'server_name' => $serverName,
            'upstream_host' => 'app',
            'upstream_port' => 3000,
            'enabled' => $enabled,
        ]);
    }
}
