<?php

namespace Tests\Unit\System\Services\Webserver;

use App\System\Services\Webserver\PhpServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** What serves PHP sites behind nginx-proxy is read from the label of the host-state compose file, and nothing else. */
class PhpServerTest extends TestCase
{
    /** @return iterable<string, array{?string, string}> */
    public static function files(): iterable
    {
        yield 'no file' => [null, 'account'];
        yield 'the account variant' => ["services: {}\n", 'account'];
        yield 'apache' => ["services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server=apache\n", 'apache'];
        yield 'nginx' => ["    labels:\n      - com.panelalpha.php-server=nginx\n", 'nginx'];
        yield 'litespeed, upper case' => ["      - com.panelalpha.php-server=LiteSpeed\n", 'litespeed'];
        yield 'openlitespeed' => ["      - com.panelalpha.php-server = openlitespeed\n", 'openlitespeed'];
        yield 'an unknown server' => ["      - com.panelalpha.php-server=caddy\n", 'account'];
        yield 'nginx-proxy is the front, never a PHP server' => ["      - com.panelalpha.php-server=nginx-proxy\n", 'account'];
        yield 'the front label alone' => ["      - com.panelalpha.webserver=apache\n", 'account'];
    }

    #[DataProvider('files')]
    public function test_the_label_names_the_php_server(?string $contents, string $expected): void
    {
        $this->assertSame($expected, PhpServer::fromComposeContents($contents));
    }

    public function test_an_engine_without_the_file_keeps_apache_in_each_account(): void
    {
        $dir = sys_get_temp_dir().'/php-server-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $this->assertSame('account', PhpServer::fromEngineDir($dir));

            file_put_contents($dir.'/'.PhpServer::COMPOSE_FILE, "      - com.panelalpha.php-server=nginx\n");
            $this->assertSame('nginx', PhpServer::fromEngineDir($dir.'/'));
        } finally {
            @unlink($dir.'/'.PhpServer::COMPOSE_FILE);
            rmdir($dir);
        }
    }

    /** @return iterable<string, array{string|false, string}> */
    public static function links(): iterable
    {
        yield 'absolute, as webserver.sh makes it' => ['/opt/panelalpha/shared-hosting/docker-compose.yml-php-server-apache', 'apache'];
        yield 'relative, as bootstrap-from-source makes it' => ['docker-compose.yml-php-server-openlitespeed', 'openlitespeed'];
        yield 'the account variant' => ['/opt/panelalpha/shared-hosting/docker-compose.yml-php-server-account', 'account'];
        yield 'an unknown variant' => ['docker-compose.yml-php-server-caddy', 'account'];
        yield 'another file' => ['/opt/panelalpha/shared-hosting/docker-compose.yml-apache', 'account'];
        yield 'no link' => [false, 'account'];
    }

    #[DataProvider('links')]
    public function test_a_link_names_its_variant(string|false $target, string $expected): void
    {
        $this->assertSame($expected, PhpServer::fromLinkTarget($target));
    }

    public function test_the_shared_servers_and_their_loopback_upstream(): void
    {
        $this->assertSame(['account', 'apache', 'nginx', 'litespeed', 'openlitespeed'], PhpServer::choices());
        $this->assertTrue(PhpServer::isShared('apache'));
        $this->assertFalse(PhpServer::isShared('account'));
        $this->assertFalse(PhpServer::isShared('nginx-proxy'));
        $this->assertSame(TestNetwork::LOOPBACK.':8098', PhpServer::upstream());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function listings(): iterable
    {
        yield 'none' => ['', []];
        yield 'the one the link names' => ["shared-hosting-sites-backend-1\trunning\topenlitespeed\n", ['openlitespeed']];
        yield 'another one' => ["shared-hosting-sites-backend-1\trunning\tlitespeed\n", ['litespeed']];
        yield 'a stopped one is not running' => ["old\texited\tlitespeed\nshared-hosting-sites-backend-1\trunning\tnginx\n", ['nginx']];
        yield 'two at once' => ["a\trunning\tnginx\nb\trunning\tapache\nc\trunning\tnginx\n", ['apache', 'nginx']];
        yield 'upper case' => ["a\trunning\tLiteSpeed\n", ['litespeed']];
        yield 'a line that is not one' => ["garbage\n", []];
    }

    /** @param  list<string>  $expected */
    #[DataProvider('listings')]
    public function test_the_running_shared_php_webservers_are_read_from_their_containers(string $listing, array $expected): void
    {
        $this->assertSame($expected, PhpServer::runningFromListing($listing));
    }
}
