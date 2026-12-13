<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\System\Services\Webserver\ProxyRuleListenIp;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordsWebserverApply;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project's rule listens on `*` or an address its project binds. The address is written into the shared proxy
 * config as `listen <ip>:<port>`, and one the host does not hold fails `nginx -t`, and every site's reload on the
 * host with it.
 */
class ProxyRuleListenIpHttpTest extends TestCase
{
    use InMemoryDatabase;
    use RecordsWebserverApply;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->recordWebserverApply();
        $this->withoutMiddleware(Authenticate::class);
        Setting::set('default_ipv4', TestNetwork::private(5));
        Setting::set('default_ipv6', '2001:db8::5');
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'dind']), 'alice.test');
    }

    /** @return array<string, mixed> */
    private function rule(?string $listenIp, int $port = 17102, array $extra = []): array
    {
        return $extra + ['owner_scope' => 'user', 'username' => 'alice', 'transport' => 'tcp', 'listen_ip' => $listenIp,
            'listen_port' => $port, 'upstream_host' => 'alice', 'upstream_port' => 3306];
    }

    public function test_a_project_rule_on_an_address_its_project_does_not_bind_is_refused(): void
    {
        $foreign = [
            TestNetwork::public(9),     // an address no project holds, as in the report
            TestNetwork::private(6),    // the host's subnet, another address
            TestNetwork::LOOPBACK,
            TestNetwork::ANY,
            '::',
            '2001:db8::6',
        ];
        foreach ($foreign as $index => $listenIp) {
            $this->postJson('/api/proxy-rules', $this->rule($listenIp, 17110 + $index))
                ->assertStatus(422)
                ->assertJsonPath('errors.listen_ip.0', ProxyRuleListenIp::REFUSAL);
        }
        // The same on http, where the vhost would carry it.
        $this->postJson('/api/proxy-rules', $this->rule(TestNetwork::public(9), 8089, [
            'transport' => 'http', 'server_name' => 'alice.test', 'upstream_port' => 80,
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.listen_ip.0', ProxyRuleListenIp::REFUSAL);

        $this->assertSame(0, ProxyRule::query()->count());
        $this->assertWebserverApplied(0);
    }

    public function test_a_project_rule_on_star_or_its_own_address_is_stored(): void
    {
        $this->postJson('/api/proxy-rules', $this->rule('*', 17102))->assertCreated();
        $this->postJson('/api/proxy-rules', $this->rule(null, 17103))->assertCreated();
        $this->postJson('/api/proxy-rules', $this->rule(TestNetwork::private(5), 17104))->assertCreated();
        // One address, written another way.
        $this->postJson('/api/proxy-rules', $this->rule('2001:0db8:0000::5', 17105))->assertCreated();

        $this->assertSame(
            ['*', '*', TestNetwork::private(5), '2001:0db8:0000::5'],
            ProxyRule::query()->orderBy('listen_port')->pluck('listen_ip')->all()
        );
        $this->assertWebserverApplied(4);
    }

    /** The operator's own rules are not limited, as their upstreams are not. */
    public function test_a_system_rule_may_name_any_address(): void
    {
        $this->postJson('/api/proxy-rules', $this->rule(TestNetwork::public(9), 17106, [
            'owner_scope' => 'system', 'username' => null, 'upstream_host' => TestNetwork::private(7),
        ]))->assertCreated();

        $this->assertSame('system', ProxyRule::query()->sole()->owner_scope);
    }
}
