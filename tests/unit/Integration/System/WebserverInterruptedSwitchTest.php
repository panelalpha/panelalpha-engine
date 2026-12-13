<?php

namespace Tests\Integration\System;

use App\Http\Middleware\Authenticate;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\PhpServer;
use App\System\Services\Webserver\ProxyServer;
use Illuminate\Support\Facades\Cache;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A proxy-server switch interrupted by a restart of the host: the links already name nginx-proxy in front while apache,
 * the edge server it was leaving, still holds 80/443 and the internal nginx-proxy is left running. The engine read the
 * links alone: a repeat of the switch was "already active" and a PHP webserver switch was let through and failed.
 */
class WebserverInterruptedSwitchTest extends TestCase
{
    private string $engine;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        $this->engine = sys_get_temp_dir().'/webserver-interrupted-'.bin2hex(random_bytes(4));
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
        // As webserver.sh leaves them a moment into apache -> nginx-proxy: every link at the target.
        symlink("{$this->engine}/docker-compose.yml-nginx-proxy", "{$this->engine}/".ProxyServer::COMPOSE_FILE);
        symlink("{$this->engine}/docker-compose.yml-php-server-apache", "{$this->engine}/".PhpServer::COMPOSE_FILE);
        symlink("{$this->engine}/".ProxyServer::INTERNAL_COMPOSE_NONE, "{$this->engine}/".ProxyServer::COMPOSE_INTERNAL_FILE);
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->forget();
        exec('rm -rf '.escapeshellarg($this->engine));
        parent::tearDown();
    }

    public function test_apache_still_in_front_with_the_internal_proxy_left_is_reported_and_not_already_active(): void
    {
        $host = $this->host(
            self::container('sites-http', 'apache'),
            self::container('sites-proxy', 'nginx-proxy'),
            self::container('sites-backend', 'apache'),
        );
        $webserver = new Webserver($host);

        $this->assertStringContainsString("'apache' holds them", (string) $webserver->topologyProblem());
        $this->assertFalse($webserver->isProxyServerActive('nginx-proxy'));
        $this->forget();
        $this->assertFalse($webserver->isActive('apache'));
    }

    /** The front came back as nginx-proxy, but the internal one still holds the ports it needs. */
    public function test_an_internal_proxy_left_beside_the_front_is_reported_and_not_already_active(): void
    {
        $host = $this->host(
            self::container('sites-http', 'nginx-proxy', 'restarting'),
            self::container('sites-proxy', 'nginx-proxy'),
            self::container('sites-backend', 'apache'),
        );
        $webserver = new Webserver($host);

        $this->assertStringContainsString('internal nginx-proxy container is left', (string) $webserver->topologyProblem());
        $this->assertFalse($webserver->isProxyServerActive('nginx-proxy'));
        $this->forget();
        $this->assertFalse($webserver->isActive('apache'));
    }

    public function test_nginx_proxy_without_the_php_webserver_it_names_is_not_already_active(): void
    {
        $host = $this->host(self::container('sites-http', 'nginx-proxy'));
        $host->backendRunning = false;

        $this->assertFalse((new Webserver($host))->isProxyServerActive('nginx-proxy'));
    }

    public function test_a_host_that_matches_its_links_is_already_active(): void
    {
        $host = $this->host(self::container('sites-http', 'nginx-proxy'), self::container('sites-backend', 'apache'));
        $webserver = new Webserver($host);

        $this->assertNull($webserver->topologyProblem());
        $this->assertTrue($webserver->isProxyServerActive('nginx-proxy'));
        $this->forget();
        $this->assertTrue($webserver->isActive('apache'));
    }

    /** Let through, it failed, its rollback failed, and two nginx-proxy containers fought over 80/443 across reboots. */
    public function test_a_php_webserver_switch_is_refused_until_the_proxy_server_switch_is_completed(): void
    {
        $this->withoutMiddleware(Authenticate::class);
        $host = $this->host(self::container('sites-http', 'apache'), self::container('sites-proxy', 'nginx-proxy'));
        $this->app->instance(System::class, $host);

        foreach ([['/api/system/php-webserver', 'php_webserver'], ['/api/system/change-webserver', 'new_webserver']] as [$url, $field]) {
            $this->putJson($url, [$field => 'account'])
                ->assertUnprocessable()
                ->assertJsonPath("errors.{$field}.0", fn (string $message): bool => str_starts_with($message, 'A proxy server switch did not finish')
                    && str_contains($message, "Choose the proxy server 'nginx-proxy' again first"));
        }
        $this->assertSame([], $host->switches);
    }

    private function host(string ...$containers): InterruptedSwitchHost
    {
        $host = new InterruptedSwitchHost($this->engine);
        $host->containers = implode("\n", $containers)."\n";

        return $host;
    }

    private static function container(string $service, string $slug, string $state = 'running'): string
    {
        $label = $service === 'sites-backend' ? PhpServer::LABEL : ProxyServer::LABEL;

        return (string) json_encode([
            'Service' => $service, 'State' => $state, 'Health' => null, 'StartedAt' => '2026-12-13T04:06:40Z',
            'FinishedAt' => '0001-01-01T00:00:00Z', 'ExitCode' => 0, 'RestartCount' => 0,
            'Image' => 'ghcr.io/panelalpha/engine-apache:v2.5.0', 'Labels' => [$label => $slug],
        ]);
    }

    private function forget(): void
    {
        Cache::flush();
        foreach (['currentWebserver', 'currentPhpServer', 'edge'] as $memo) {
            (new ReflectionProperty(Webserver::class, $memo))->setValue(null, null);
        }
    }
}

/** The host after the restart: its webserver containers as the broker lists them, sites-http and sites-backend up. */
final class InterruptedSwitchHost extends System
{
    public string $containers = '';

    public bool $backendRunning = true;

    /** @var list<string> */
    public array $switches = [];

    public function __construct(private string $engineDir) {}

    public function engineDirPath(): string
    {
        return $this->engineDir;
    }

    public function webserver(): Webserver
    {
        return new Webserver($this);
    }

    public function isComposeServiceRunning(string $service): bool
    {
        return match ($service) {
            'sites-http' => true,
            PhpServer::SERVICE => $this->backendRunning,
            default => false,
        };
    }

    public function isChangeWebserverScriptRunning(): bool
    {
        return false;
    }

    public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
    {
        $this->switches[] = $newWebserver;
    }

    public function getLatestChangeWebserverInfo(): ?array
    {
        return null;
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        foreach ((array) $cmd as $word) {
            if ($word === 'compose.engineWebserverContainers') {
                return $this->containers;
            }
            if ($word === 'docker.containersLabelled') {
                return $this->backendRunning ? "shared-hosting-sites-backend-1\trunning\tapache\n" : '';
            }
        }

        return '';
    }
}
