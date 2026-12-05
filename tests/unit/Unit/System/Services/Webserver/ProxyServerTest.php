<?php

namespace Tests\Unit\System\Services\Webserver;

use App\System\Services\Webserver\ProxyServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * What holds 80/443 is read from the label of the host-state compose file, and nothing else: nginx-proxy, or one of the
 * four edge servers.
 */
class ProxyServerTest extends TestCase
{
    /** @return iterable<string, array{?string, string}> */
    public static function files(): iterable
    {
        yield 'no file' => [null, 'nginx-proxy'];
        yield 'the nginx-proxy front' => ["      - com.panelalpha.webserver=nginx-proxy\n", 'nginx-proxy'];
        yield 'apache at the edge' => ["      - com.panelalpha.webserver=apache\n", 'apache'];
        yield 'nginx at the edge' => ["      - com.panelalpha.webserver=nginx\n", 'nginx'];
        yield 'litespeed, upper case' => ["      - com.panelalpha.webserver=LiteSpeed\n", 'litespeed'];
        yield 'openlitespeed' => ["      - com.panelalpha.webserver = openlitespeed\n", 'openlitespeed'];
        yield 'an unknown server is no proxy server' => ["      - com.panelalpha.webserver=caddy\n", 'nginx-proxy'];
        yield 'the PHP server label alone' => ["      - com.panelalpha.php-server=apache\n", 'nginx-proxy'];
    }

    #[DataProvider('files')]
    public function test_the_label_names_the_proxy_server(?string $contents, string $expected): void
    {
        $this->assertSame($expected, ProxyServer::fromComposeContents($contents));
    }

    /** @return iterable<string, array{string|false, string}> */
    public static function links(): iterable
    {
        yield 'absolute, as webserver.sh makes it' => ['/opt/panelalpha/shared-hosting/docker-compose.yml-apache', 'apache'];
        yield 'relative, as the installer makes it' => ['docker-compose.yml-nginx-proxy', 'nginx-proxy'];
        yield 'an edge server' => ['/opt/panelalpha/shared-hosting/docker-compose.yml-openlitespeed', 'openlitespeed'];
        yield 'an unknown variant' => ['docker-compose.yml-caddy', 'nginx-proxy'];
        yield 'the PHP server, not the front' => ['/opt/panelalpha/shared-hosting/docker-compose.yml-php-server-apache', 'nginx-proxy'];
        yield 'no link' => [false, 'nginx-proxy'];
    }

    #[DataProvider('links')]
    public function test_a_link_names_its_variant(string|false $target, string $expected): void
    {
        $this->assertSame($expected, ProxyServer::fromLinkTarget($target));
    }

    public function test_an_engine_without_the_link_runs_nginx_proxy(): void
    {
        $dir = sys_get_temp_dir().'/proxy-server-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $this->assertSame('nginx-proxy', ProxyServer::fromEngineDir($dir));

            file_put_contents($dir.'/'.ProxyServer::COMPOSE_FILE, "      - com.panelalpha.webserver=apache\n");
            $this->assertSame('apache', ProxyServer::fromEngineDir($dir.'/'));
            // The internal link is what says edge mode; a front alone does not.
            $this->assertSame('none', ProxyServer::internalFromEngineDir($dir.'/'));
        } finally {
            @unlink($dir.'/'.ProxyServer::COMPOSE_FILE);
            rmdir($dir);
        }
    }

    public function test_the_choices_and_the_loopback_hop(): void
    {
        $this->assertSame(['nginx-proxy', 'apache', 'nginx', 'litespeed', 'openlitespeed'], ProxyServer::choices());
        $this->assertTrue(ProxyServer::isEdge('apache'));
        $this->assertFalse(ProxyServer::isEdge('nginx-proxy'));
        $this->assertFalse(ProxyServer::isKnown('caddy'));
        $this->assertSame(TestNetwork::LOOPBACK.':8099', ProxyServer::internalUpstream());
        $this->assertSame('sites-proxy', ProxyServer::INTERNAL_SERVICE);
    }

    public function test_an_edge_server_is_the_php_webserver_and_nginx_proxy_is_not(): void
    {
        $this->assertSame('apache', ProxyServer::phpWebserverFor('apache', 'account'));
        $this->assertSame('account', ProxyServer::phpWebserverFor('nginx-proxy', 'account'));
        $this->assertSame('litespeed', ProxyServer::phpWebserverFor('nginx-proxy', 'litespeed'));
    }
}
