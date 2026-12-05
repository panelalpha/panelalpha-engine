<?php

namespace Tests\Integration\System\Webserver;

use App\System\Services\Webserver;
use App\System\Services\Webserver\ProxyServer;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Edge mode is the host state's two links agreeing: the front is an edge server and the internal nginx-proxy is
 * included. Either alone is not an edge: an engine fronted by Apache from before the nginx-proxy front has no internal
 * link, and nginx-proxy beside an internal link a broken switch left must not render as an edge server too.
 */
class EdgeModeTest extends TestCase
{
    private string $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = sys_get_temp_dir().'/edge-mode-'.bin2hex(random_bytes(4));
        mkdir($this->engine);
        foreach (['nginx-proxy', ...ProxyServer::EDGE] as $server) {
            file_put_contents("{$this->engine}/docker-compose.yml-{$server}", "services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver={$server}\n");
        }
        file_put_contents("{$this->engine}/".ProxyServer::INTERNAL_COMPOSE_NONE, "services: {}\n");
        file_put_contents("{$this->engine}/".ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY, "services:\n  sites-proxy: {}\n");
    }

    protected function tearDown(): void
    {
        $this->forget();
        exec('rm -rf '.escapeshellarg($this->engine));
        parent::tearDown();
    }

    public function test_an_edge_server_with_the_internal_proxy_is_edge_mode(): void
    {
        $this->assertTrue($this->webserver('apache', ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY)->isEdge());
    }

    public function test_an_apache_front_from_before_the_nginx_proxy_front_is_not_an_edge(): void
    {
        $this->assertFalse($this->webserver('apache', null)->isEdge());
        $this->assertFalse($this->webserver('apache', ProxyServer::INTERNAL_COMPOSE_NONE)->isEdge());
    }

    public function test_nginx_proxy_beside_a_leftover_internal_link_is_not_an_edge(): void
    {
        $webserver = $this->webserver('nginx-proxy', ProxyServer::INTERNAL_COMPOSE_NGINX_PROXY);

        $this->assertFalse($webserver->isEdge());
        $this->assertNull($webserver->internalProxyDriver(), 'no second nginx-proxy renders the same vhosts');
    }

    private function webserver(string $front, ?string $internal): Webserver
    {
        $this->forget();
        foreach ([ProxyServer::COMPOSE_FILE, ProxyServer::COMPOSE_INTERNAL_FILE] as $link) {
            @unlink("{$this->engine}/{$link}");
        }
        symlink("{$this->engine}/docker-compose.yml-{$front}", "{$this->engine}/".ProxyServer::COMPOSE_FILE);
        if ($internal !== null) {
            symlink("{$this->engine}/{$internal}", "{$this->engine}/".ProxyServer::COMPOSE_INTERNAL_FILE);
        }

        return new Webserver(new WebserverHostDouble(dirname(base_path()).'/templates', $this->engine));
    }

    private function forget(): void
    {
        foreach (['currentWebserver', 'currentPhpServer', 'edge'] as $memo) {
            (new ReflectionProperty(Webserver::class, $memo))->setValue(null, null);
        }
    }
}
