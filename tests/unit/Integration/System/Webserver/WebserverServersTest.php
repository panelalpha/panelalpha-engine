<?php

namespace Tests\Integration\System\Webserver;

use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\PhpServer;
use App\System\Services\Webserver\ProxyServer;
use App\System\Services\Webserver\WebserverServers;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * GET /system/info named the configured webservers only: whether each runs, the internal nginx-proxy behind an edge
 * and the shared PHP server's own entry were missing. `servers` is one entry per webserver container of the mode, a
 * stopped or missing one as such, then any other webserver container the engine still has.
 */
class WebserverServersTest extends TestCase
{
    use InMemoryDatabase;

    private string $engine;

    private ServersHost $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['cache.default' => 'array', 'env.APP_LITE_PROXY_ENABLED' => false]);
        Cache::flush();
        $this->engine = sys_get_temp_dir().'/webserver-servers-'.bin2hex(random_bytes(4));
        mkdir($this->engine);
        foreach (['nginx-proxy', ...ProxyServer::EDGE] as $server) {
            file_put_contents("{$this->engine}/docker-compose.yml-{$server}", "services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver={$server}\n");
        }
        foreach (PhpServer::SHARED as $server) {
            file_put_contents("{$this->engine}/docker-compose.yml-php-server-{$server}", "services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server={$server}\n");
        }
        file_put_contents("{$this->engine}/docker-compose.yml-php-server-account", "services: {}\n");
        file_put_contents("{$this->engine}/".ProxyServer::INTERNAL_COMPOSE_NONE, "services: {}\n");
        file_put_contents("{$this->engine}/".ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY, "services:\n  sites-proxy: {}\n");
        $this->host = new ServersHost($this->engine);
        $this->host->answers = [
            'compose.nginxVersion' => 'nginx version: nginx/1.31.9',
            'compose.apacheVersion' => "Server version: Apache/2.4.67 (Unix)\nServer built: today",
            'compose.litespeedVersion' => "6.3.4\n",
            'compose.proxyNginxVersion' => 'nginx version: nginx/1.31.8',
            'compose.phpServerNginxVersion' => 'nginx version: nginx/1.31.7',
            'compose.phpServerApacheVersion' => 'Server version: Apache/2.4.66 (Unix)',
            'compose.phpServerLitespeedVersion' => "1.8.3\n",
        ];
    }

    protected function tearDown(): void
    {
        $this->forget();
        exec('rm -rf '.escapeshellarg($this->engine));
        parent::tearDown();
    }

    public function test_nginx_proxy_with_php_in_the_account_containers_is_one_front(): void
    {
        $this->containers(self::container('sites-http', 'nginx-proxy'));

        $servers = $this->servers('nginx-proxy', 'account', null);

        $this->assertCount(1, $servers);
        $this->assertSame(['front', 'sites-http', 'nginx-proxy', 'nginx-proxy', '1.31.9', true, 'running'], self::summary($servers[0]));
        $this->assertSame('2026-12-06T10:00:00.5Z', $servers[0]['started_at']);
        $this->assertNull($servers[0]['finished_at'], 'a running server has not stopped');
        $this->assertSame('ghcr.io/panelalpha/app-nginx:v2.5.0', $servers[0]['image']);
        $this->assertSame([['port' => 80, 'address' => '*', 'purpose' => 'http'], ['port' => 443, 'address' => '*', 'purpose' => 'https']], $servers[0]['ports']);
    }

    public function test_a_shared_php_server_has_its_own_entry_and_its_own_version(): void
    {
        $this->containers(self::container('sites-http', 'nginx-proxy'), self::container('sites-backend', 'apache'));

        $servers = $this->servers('nginx-proxy', 'apache', null);

        $this->assertSame(['front', 'php_webserver'], array_column($servers, 'role'));
        $this->assertSame(['php_webserver', 'sites-backend', 'apache', 'Apache', '2.4.66', true, 'running'], self::summary($servers[1]));
        $this->assertSame([['port' => 8098, 'address' => TestNetwork::LOOPBACK, 'purpose' => 'php_sites']], $servers[1]['ports']);
        $this->assertContains('compose.phpServerApacheVersion', $this->host->asked, 'read in sites-backend, not in the front');
        $this->assertNotContains('compose.apacheVersion', $this->host->asked);
    }

    public function test_a_shared_litespeed_holds_its_web_admin_port_too(): void
    {
        $this->containers(self::container('sites-http', 'nginx-proxy'), self::container('sites-backend', 'openlitespeed'));

        $servers = $this->servers('nginx-proxy', 'openlitespeed', null);

        $this->assertSame('1.8.3', $servers[1]['version']);
        $this->assertSame([8098, 7080], array_column($servers[1]['ports'], 'port'));
    }

    public function test_an_edge_server_and_the_internal_nginx_proxy_behind_it(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_AA_PORT' => 8443, 'env.APP_LITE_CA_PORT' => 443]);
        $this->containers(self::container('sites-http', 'apache'), self::container('sites-proxy', 'nginx-proxy'));

        $servers = $this->servers('apache', 'account', ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY);

        $this->assertSame(['edge', 'sites-http', 'apache', 'Apache', '2.4.67', true, 'running'], self::summary($servers[0]));
        $this->assertSame(['internal_proxy', 'sites-proxy', 'nginx-proxy', 'nginx-proxy', '1.31.8', true, 'running'], self::summary($servers[1]));
        $this->assertSame([80, 443], array_column($servers[0]['ports'], 'port'), 'the edge holds 80/443 only');
        $this->assertSame(
            [['port' => 8099, 'address' => TestNetwork::LOOPBACK, 'purpose' => 'internal_http'], ['port' => 8443, 'address' => '*', 'purpose' => 'admin_area']],
            $servers[1]['ports'],
            'the internal proxy keeps the Admin Area port'
        );
    }

    public function test_a_stopped_server_shows_as_stopped_without_asking_its_version(): void
    {
        $this->containers(
            self::container('sites-http', 'litespeed'),
            self::container('sites-proxy', 'nginx-proxy', state: 'exited', finishedAt: '2026-12-06T11:00:00Z', exitCode: 137),
        );

        $servers = $this->servers('litespeed', 'account', ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY);

        $this->assertSame('6.3.4', $servers[0]['version']);
        $this->assertSame([80, 443, 7080], array_column($servers[0]['ports'], 'port'));
        $this->assertSame(['internal_proxy', 'sites-proxy', 'nginx-proxy', 'nginx-proxy', null, true, 'exited'], self::summary($servers[1]));
        $this->assertSame('2026-12-06T11:00:00Z', $servers[1]['finished_at']);
        $this->assertSame(137, $servers[1]['exit_code']);
        $this->assertNotContains('compose.proxyNginxVersion', $this->host->asked);
    }

    public function test_a_server_with_no_container_is_missing_not_left_out(): void
    {
        $this->containers(self::container('sites-http', 'nginx'));

        $servers = $this->servers('nginx', 'account', ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY);

        $this->assertSame(['internal_proxy', 'sites-proxy', 'nginx-proxy', 'nginx-proxy', null, true, 'missing'], self::summary($servers[1]));
        $this->assertNull($servers[1]['started_at']);
        $this->assertSame([8099], array_column($servers[1]['ports'], 'port'));
    }

    public function test_a_1x_front_not_moved_yet_is_the_front_and_holds_the_panels_ports(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_AA_PORT' => 8443, 'env.APP_LITE_CA_PORT' => 443]);
        $this->containers(self::container('sites-http', 'apache'));

        $servers = $this->servers('apache', 'account', null);

        $this->assertCount(1, $servers);
        $this->assertSame(['front', 'sites-http', 'apache', 'Apache', '2.4.67', true, 'running'], self::summary($servers[0]));
        $this->assertSame([80, 443, 8443], array_column($servers[0]['ports'], 'port'));
    }

    public function test_a_container_the_mode_no_longer_has_is_reported_unconfigured(): void
    {
        // A switch back from the edge in progress: the link names nginx-proxy, the apache front and the internal proxy
        // still run.
        $this->containers(self::container('sites-http', 'apache'), self::container('sites-proxy', 'nginx-proxy'));

        $servers = $this->servers('nginx-proxy', 'account', ProxyServer::INTERNAL_COMPOSE_NONE);

        $this->assertSame(
            [['front', 'nginx-proxy', true, 'missing'], ['front', 'apache', false, 'running'], ['internal_proxy', 'nginx-proxy', false, 'running']],
            array_map(static fn (array $s): array => [$s['role'], $s['slug'], $s['configured'], $s['state']], $servers)
        );
    }

    public function test_a_projects_extra_https_port_is_held_by_nginx_proxy(): void
    {
        $user = $this->makeUser('alice');
        $domain = $this->makeMainDomain($user, 'alice.example.test');
        $domain->details = [...$domain->details, 'https_ports' => [443, 9443]];
        $domain->save();
        $this->containers(self::container('sites-http', 'nginx-proxy'));

        $servers = $this->servers('nginx-proxy', 'account', null);

        $this->assertSame(['port' => 9443, 'address' => '*', 'purpose' => 'project_https'], $servers[0]['ports'][2]);
    }

    public function test_the_states_are_unknown_when_the_broker_cannot_list_them(): void
    {
        $this->host->fails = true;

        $servers = $this->servers('apache', 'account', ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY);

        $this->assertSame(['unknown', 'unknown'], array_column($servers, 'state'));
        $this->assertSame([true, true], array_column($servers, 'configured'));
    }

    public function test_the_containers_are_asked_once_a_few_seconds(): void
    {
        $this->containers(self::container('sites-http', 'nginx-proxy'));
        $this->servers('nginx-proxy', 'account', null);
        $this->servers('nginx-proxy', 'account', null);
        $this->assertSame(1, $this->asks('compose.engineWebserverContainers'));

        $this->travel(WebserverServers::CONTAINERS_CACHE_SECONDS + 1)->seconds();
        $this->servers('nginx-proxy', 'account', null);
        $this->assertSame(2, $this->asks('compose.engineWebserverContainers'));
    }

    public function test_get_details_carries_the_servers_beside_the_existing_fields(): void
    {
        $this->containers(self::container('sites-http', 'nginx-proxy'));
        $this->link('nginx-proxy', 'account', null);

        $details = (new Webserver($this->host))->getDetails();

        foreach (['name', 'version', 'slug', 'proxy_server', 'proxy_server_choices', 'edge_mode', 'php_webserver', 'php', 'servers'] as $key) {
            $this->assertArrayHasKey($key, $details);
        }
        $this->assertSame('running', $details['servers'][0]['state']);
    }

    /** @return list<array<string, mixed>> */
    private function servers(string $front, string $phpServer, ?string $internal): array
    {
        $this->link($front, $phpServer, $internal);

        return (new Webserver($this->host))->servers();
    }

    private function link(string $front, string $phpServer, ?string $internal): void
    {
        $this->forget();
        foreach ([ProxyServer::COMPOSE_FILE, ProxyServer::COMPOSE_INTERNAL_FILE, PhpServer::COMPOSE_FILE] as $link) {
            @unlink("{$this->engine}/{$link}");
        }
        symlink("{$this->engine}/docker-compose.yml-{$front}", "{$this->engine}/".ProxyServer::COMPOSE_FILE);
        symlink("{$this->engine}/docker-compose.yml-php-server-{$phpServer}", "{$this->engine}/".PhpServer::COMPOSE_FILE);
        if ($internal !== null) {
            symlink("{$this->engine}/{$internal}", "{$this->engine}/".ProxyServer::COMPOSE_INTERNAL_FILE);
        }
    }

    private function containers(string ...$lines): void
    {
        $this->host->answers['compose.engineWebserverContainers'] = implode("\n", $lines)."\n";
    }

    private function asks(string $action): int
    {
        return count(array_keys($this->host->asked, $action, true));
    }

    private static function container(string $service, string $slug, string $state = 'running', string $finishedAt = '0001-01-01T00:00:00Z', int $exitCode = 0): string
    {
        $label = $service === 'sites-backend' ? 'com.panelalpha.php-server' : 'com.panelalpha.webserver';

        return (string) json_encode([
            'Service' => $service, 'State' => $state, 'Health' => null, 'StartedAt' => '2026-12-06T10:00:00.5Z',
            'FinishedAt' => $finishedAt, 'ExitCode' => $exitCode, 'RestartCount' => 0,
            'Image' => 'ghcr.io/panelalpha/app-nginx:v2.5.0', 'Labels' => [$label => $slug],
        ]);
    }

    /**
     * @param  array<string, mixed>  $server
     * @return list<mixed>
     */
    private static function summary(array $server): array
    {
        return [$server['role'], $server['service'], $server['slug'], $server['name'], $server['version'], $server['configured'], $server['state']];
    }

    private function forget(): void
    {
        foreach (['currentWebserver', 'currentPhpServer', 'edge'] as $memo) {
            (new ReflectionProperty(Webserver::class, $memo))->setValue(null, null);
        }
    }
}

/** A host whose broker answers each action with a canned output, and records which it was asked. */
final class ServersHost extends System
{
    /** @var array<string, string> */
    public array $answers = [];

    /** @var list<string> */
    public array $asked = [];

    public bool $fails = false;

    public function __construct(private string $engineDir) {}

    public function engineDirPath(): string
    {
        return $this->engineDir;
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $action = '';
        foreach ((array) $cmd as $word) {
            if (preg_match('/^compose\.\w+$/', (string) $word) === 1) {
                $action = (string) $word;
                break;
            }
        }
        $this->asked[] = $action;
        if ($this->fails) {
            throw new \RuntimeException('broker down');
        }

        return $this->answers[$action] ?? '';
    }
}
