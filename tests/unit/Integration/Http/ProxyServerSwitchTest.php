<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use App\System\Services\Webserver;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * PUT /system/proxy-server switches the server on 80/443, and edge mode takes the PHP webserver away from
 * PUT /system/php-webserver: the edge server is both.
 */
class ProxyServerSwitchTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
    }

    public function test_an_edge_server_is_switched_to_through_the_proxy_server_script(): void
    {
        $system = $this->use();

        foreach (['apache', 'nginx', 'litespeed', 'openlitespeed'] as $server) {
            $this->putJson('/api/system/proxy-server', ['proxy_server' => $server])
                ->assertOk()
                ->assertExactJson(['data' => ['exit_code' => 0]]);
        }

        $this->assertSame(['apache', 'nginx', 'litespeed', 'openlitespeed'], $system->proxySwitches);
        $this->assertSame([], $system->webserverSwitches);
    }

    public function test_nginx_proxy_is_switched_to_the_same_way(): void
    {
        $system = $this->use(activeProxy: 'apache');

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx-proxy'])
            ->assertOk()
            ->assertExactJson(['data' => ['exit_code' => 0]]);

        $this->assertSame(['nginx-proxy'], $system->proxySwitches);
    }

    /** The edge server's own vhosts for PHP sites carry no password gate; nginx-proxy keeps it for Docker projects. */
    public function test_an_edge_server_is_refused_while_a_php_site_has_a_site_password(): void
    {
        $system = $this->use();
        $protected = [SitePasswordProtection::DETAIL_ENABLED => true, SitePasswordProtection::DETAIL_HASH => password_hash('pw', PASSWORD_BCRYPT)];
        $this->makeUser('shop', $protected);
        $this->makeUser('app', ['template' => 'dind'] + $protected);
        $this->makeUser('blog');

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'site_password_not_enforced')
            ->assertJsonPath('problems.0.projects', ['shop']);

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx-proxy'])->assertOk();

        $this->assertSame(['nginx-proxy'], $system->proxySwitches);
    }

    /** The edge server's own vhosts for PHP sites apply no IP rules either. */
    public function test_an_edge_server_is_refused_while_a_php_site_has_ip_rules(): void
    {
        $system = $this->use();
        $rules = [SiteIpAccess::DETAIL => [['id' => 'r1', 'action' => 'deny', 'address' => '2001:db8::/32', 'note' => null, 'created_at' => '2026-12-21T00:00:00Z']]];
        $this->makeUser('shop', $rules);
        $this->makeUser('app', ['template' => 'dind'] + $rules);

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'apache'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ip_access_not_enforced')
            ->assertJsonPath('problems.0.projects', ['shop']);

        $this->assertSame([], $system->proxySwitches);
    }

    public function test_the_proxy_server_already_active_runs_nothing(): void
    {
        $system = $this->use(activeProxy: 'nginx-proxy');

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx-proxy'])
            ->assertOk()
            ->assertJsonPath('message', "Proxy server 'nginx-proxy' is already active; nothing was changed");

        $this->assertSame([], $system->proxySwitches);
    }

    public function test_an_unknown_proxy_server_and_a_serial_number_for_another_are_refused(): void
    {
        $system = $this->use();

        foreach (['caddy', '', 'internal'] as $value) {
            $this->putJson('/api/system/proxy-server', ['proxy_server' => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['proxy_server']);
        }

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx', 'serial_number' => 'ABC'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.serial_number.0', 'Serial number is only supported when switching to LiteSpeed');

        $this->assertSame([], $system->proxySwitches);
    }

    public function test_a_running_change_answers_409(): void
    {
        $system = $this->use(running: true);

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Change webserver script is already running');

        $this->assertSame([], $system->proxySwitches);
    }

    public function test_the_php_webserver_cannot_be_chosen_in_edge_mode(): void
    {
        $system = $this->use(edge: true, edgeServer: 'apache');

        foreach (['account', 'nginx', 'litespeed'] as $value) {
            $this->putJson('/api/system/php-webserver', ['php_webserver' => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['php_webserver'])
                ->assertJsonPath(
                    'errors.php_webserver.0',
                    "The proxy server is 'apache': in edge mode the PHP webserver is the edge server itself. "
                    .'Choose nginx-proxy as the proxy server first, which makes it the shared PHP webserver behind nginx-proxy.'
                );
        }

        // The earlier spelling of the same endpoint refuses the same way.
        $this->putJson('/api/system/change-webserver', ['new_webserver' => 'nginx'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['new_webserver']);

        $this->assertSame([], $system->webserverSwitches);
    }

    public function test_the_php_webserver_is_switchable_again_once_nginx_proxy_is_the_proxy_server(): void
    {
        $system = $this->use(edge: false);

        $this->putJson('/api/system/php-webserver', ['php_webserver' => 'nginx'])->assertOk();

        $this->assertSame(['nginx'], $system->webserverSwitches);
    }

    private function system(
        ?string $activeProxy = null,
        bool $running = false,
        bool $edge = false,
        string $edgeServer = 'apache',
    ): System {
        return new class ($activeProxy, $running, $edge, $edgeServer) extends System {
            /** @var list<string> */
            public array $proxySwitches = [];

            /** @var list<string> */
            public array $webserverSwitches = [];

            public function __construct(
                private ?string $activeProxy,
                private bool $running,
                private bool $edge,
                private string $edgeServer,
            ) {}

            public function webserver(): Webserver
            {
                return new class ($this, $this->edge, $this->edgeServer) extends Webserver {
                    public function __construct(private System $host, private bool $edgeMode, private string $edgeServer) {}

                    public function isEdge(): bool
                    {
                        return $this->edgeMode;
                    }

                    public function proxyServer(): string
                    {
                        return $this->edgeMode ? $this->edgeServer : 'nginx-proxy';
                    }
                };
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return $this->running;
            }

            public function isProxyServerActive(string $proxyServer): bool
            {
                return $proxyServer === $this->activeProxy;
            }

            public function isWebserverActive(string $webserver): bool
            {
                return false;
            }

            public function runChangeProxyServerScript(string $proxyServer, ?string $serialNumber = null): void
            {
                $this->proxySwitches[] = $proxyServer;
            }

            public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
            {
                $this->webserverSwitches[] = $newWebserver;
            }

            public function getLatestChangeWebserverInfo(): ?array
            {
                return ['exit_code' => 0];
            }
        };
    }

    private function use(
        ?string $activeProxy = null,
        bool $running = false,
        bool $edge = false,
        string $edgeServer = 'apache',
    ): System {
        $system = $this->system($activeProxy, $running, $edge, $edgeServer);
        $this->app->instance(System::class, $system);

        return $system;
    }
}
