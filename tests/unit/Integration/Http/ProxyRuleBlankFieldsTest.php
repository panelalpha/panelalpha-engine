<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Mcp\Tools\Api\ProxyRules\ProxyRuleCreateTool;
use App\Mcp\Tools\Api\ProxyRules\ProxyRuleUpdateTool;
use App\Models\ProxyRule;
use App\System;
use App\System\Services\Webserver\RoutingCompiler;
use Laravel\Mcp\Request;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordsWebserverApply;
use Tests\TestCase;

/**
 * MCP sends a blank field as `""` where REST's middleware has made it null. A proxy rule stored with a `""` server
 * name rendered `server_name ;`, a `""` listen address `listen :port;`, and nginx then refused the configuration of
 * every site on the host. Both callers now store the same rule, and a `""` already stored renders as no name.
 */
class ProxyRuleBlankFieldsTest extends TestCase
{
    use InMemoryDatabase;
    use RecordsWebserverApply;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->recordWebserverApply();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'dind']), 'alice.test');
    }

    /** @return array<string, mixed> */
    private static function rule(int $port, array $extra = []): array
    {
        return $extra + ['owner_scope' => 'user', 'transport' => 'http', 'listen_port' => $port,
            'upstream_host' => 'alice', 'upstream_port' => 80];
    }

    /** @param array<string, mixed> $arguments */
    private function mcpCreate(array $arguments): ProxyRule
    {
        $response = (new ProxyRuleCreateTool)->handle(new Request(['name' => 'alice'] + $arguments));
        $this->assertFalse($response->isError(), (string) $response->content());

        return ProxyRule::query()->where('listen_port', $arguments['listen_port'])->sole();
    }

    public function test_a_blank_server_name_from_mcp_is_stored_as_none_as_rest_stores_it(): void
    {
        $this->postJson('/api/proxy-rules', ['username' => 'alice'] + self::rule(8397, ['server_name' => '']))->assertCreated();
        $rest = ProxyRule::query()->where('listen_port', 8397)->sole();

        $empty = $this->mcpCreate(self::rule(8398, ['server_name' => '']));
        $spaces = $this->mcpCreate(self::rule(8399, ['server_name' => '   ']));

        $this->assertNull($rest->server_name);
        $this->assertNull($empty->server_name);
        $this->assertNull($spaces->server_name);
    }

    public function test_a_name_with_spaces_around_it_from_mcp_is_stored_trimmed(): void
    {
        $rule = $this->mcpCreate(self::rule(8400, ['server_name' => ' alice.test ']));

        $this->assertSame('alice.test', $rule->server_name);
    }

    public function test_a_blank_listen_address_from_mcp_is_every_address(): void
    {
        $rule = $this->mcpCreate(self::rule(8401, ['listen_ip' => '']));

        $this->assertSame('*', $rule->listen_ip);
    }

    public function test_mcp_and_rest_refuse_the_same_server_name(): void
    {
        $rest = $this->postJson('/api/proxy-rules', ['username' => 'alice'] + self::rule(8402, ['server_name' => 'bad name']));
        $mcp = (new ProxyRuleCreateTool)->handle(new Request(['name' => 'alice'] + self::rule(8403, ['server_name' => 'bad name'])));

        $message = 'The server name must be "_" or a hostname.';
        $rest->assertStatus(422)->assertJsonPath('message', $message);
        $this->assertTrue($mcp->isError());
        $this->assertSame($message, json_decode((string) $mcp->content(), true)['data']['message'] ?? null);
        $this->assertSame(0, ProxyRule::query()->count());
    }

    public function test_a_blank_upstream_host_in_an_update_from_mcp_keeps_the_rules_own(): void
    {
        $rule = $this->mcpCreate(self::rule(8404));

        $response = (new ProxyRuleUpdateTool)->handle(new Request(['id' => $rule->id, 'upstream_host' => '', 'upstream_port' => 81]));

        $this->assertFalse($response->isError(), (string) $response->content());
        $rule->refresh();
        $this->assertSame('alice', $rule->upstream_host);
        $this->assertSame(81, (int) $rule->upstream_port);
    }

    public function test_a_blank_server_name_or_listen_address_already_stored_renders_as_none(): void
    {
        ProxyRule::query()->insert(['owner_scope' => 'system', 'transport' => 'http', 'listen_ip' => '', 'listen_port' => 8405,
            'server_name' => '', 'upstream_host' => 'alice', 'upstream_port' => 80, 'enabled' => true, 'is_generated' => false]);

        $http = array_values(array_filter(
            (new RoutingCompiler(new System))->compile([])['http'],
            static fn (array $rule): bool => (int) $rule['listen_port'] === 8405,
        ));

        $this->assertCount(1, $http);
        $this->assertSame('_', $http[0]['server_name']);
        $this->assertSame('*', $http[0]['listen_ip']);
    }
}
