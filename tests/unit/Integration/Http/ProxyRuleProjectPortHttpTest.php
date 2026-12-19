<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\ProxyRule;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordsWebserverApply;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project's rule (owner_scope user, the default) stays off the privileged ports 1-1023: sites-http listens on the
 * host's network as root, and a hosting client's rule bound 1, 500 and 1023 on the wildcard address. Only an http
 * rule on the webserver's own 80/443 is below the line. A system rule is the operator's and is not limited.
 */
class ProxyRuleProjectPortHttpTest extends TestCase
{
    use InMemoryDatabase;
    use RecordsWebserverApply;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->recordWebserverApply();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'dind']), 'shop.test');
        $any = TestNetwork::ANY;
        $this->hostListens("LISTEN 0 4096 {$any}:2011 {$any}:*");
    }

    /** @return array<string, mixed> */
    private function projectRule(string $transport, int $port, array $extra = []): array
    {
        return ['owner_scope' => 'user', 'username' => 'alice', 'transport' => $transport, 'listen_port' => $port,
            'upstream_host' => 'alice', 'upstream_port' => 80] + $extra;
    }

    public function test_a_projects_rule_on_a_privileged_port_is_refused(): void
    {
        foreach ([['tcp', 1], ['tcp', 500], ['tcp', 1023], ['udp', 53], ['http', 8]] as [$transport, $port]) {
            $extra = $transport === 'http' ? ['server_name' => 'shop.test'] : [];
            $this->postJson('/api/proxy-rules', $this->projectRule($transport, $port, $extra))
                ->assertStatus(422)
                ->assertJsonPath('errors.listen_port.0', "Port {$port} is a privileged port; a project's rule listens on 1024 or above.");
        }

        $this->assertSame(0, ProxyRule::query()->count());
        $this->assertWebserverApplied(0);
    }

    /** The integer rule accepts these, so each is refused as the privileged port it stands for. */
    public function test_a_privileged_port_sent_as_a_float_a_boolean_or_a_padded_string_is_refused(): void
    {
        foreach ([[1023.0, 1023], [100.0, 100], [true, 1], [' 22', 22]] as [$sent, $port]) {
            $body = $this->projectRule('tcp', 2000);
            $body['listen_port'] = $sent;
            $this->postJson('/api/proxy-rules', $body)
                ->assertStatus(422)
                ->assertJsonPath('errors.listen_port.0', "Port {$port} is a privileged port; a project's rule listens on 1024 or above.");
        }

        $this->assertSame(0, ProxyRule::query()->count());
        $this->assertWebserverApplied(0);
    }

    public function test_owner_scope_left_out_is_a_projects_rule_and_disabled_is_no_way_round(): void
    {
        $body = $this->projectRule('tcp', 500, ['enabled' => false]);
        unset($body['owner_scope']);
        $this->postJson('/api/proxy-rules', $body)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['listen_port']);

        $this->assertSame(0, ProxyRule::query()->count());
    }

    public function test_a_stored_projects_rule_on_a_privileged_port_is_not_switched_on(): void
    {
        /** @var ProxyRule $rule */
        $rule = ProxyRule::create([
            'owner_scope' => 'user', 'username' => 'alice', 'transport' => 'tcp', 'listen_ip' => '*', 'listen_port' => 500,
            'upstream_host' => 'alice', 'upstream_port' => 80, 'enabled' => false, 'is_generated' => false,
        ]);

        $this->putJson("/api/proxy-rules/{$rule->id}", ['enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('errors.listen_port.0', "Port 500 is a privileged port; a project's rule listens on 1024 or above.");

        $this->assertFalse((bool) $rule->fresh()?->enabled);
    }

    public function test_the_unprivileged_range_the_webservers_own_for_http_and_system_rules_are_accepted(): void
    {
        $this->postJson('/api/proxy-rules', $this->projectRule('tcp', 1024))->assertSuccessful();
        $this->postJson('/api/proxy-rules', $this->projectRule('http', 80, ['server_name' => 'shop.test']))->assertSuccessful();
        $this->postJson('/api/proxy-rules', ['owner_scope' => 'system', 'transport' => 'tcp', 'listen_port' => 500,
            'upstream_host' => 'app', 'upstream_port' => 3000])->assertSuccessful();

        $this->assertSame(3, ProxyRule::query()->count());
    }
}
