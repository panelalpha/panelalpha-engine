<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A container domain whose vhost has no certificate to name (SSL off, or a project whose directory does not exist yet,
 * so none could be made) is rendered with its plain HTTP server only: nginx refuses a whole configuration over one
 * HTTPS server body rendered on its own at http level.
 */
class DindVhostWithoutCertificateTest extends TestCase
{
    public function test_without_a_certificate_only_the_plain_http_server_is_rendered(): void
    {
        $vhost = $this->render(['ssl_enabled' => false, 'ssl_cert_pem_file' => null, 'ssl_cert_key_file' => null]);

        $this->assertSame('', $this->outsideServerBlocks($vhost), 'nothing may sit at http level');
        $this->assertSame(1, $this->serverCount($vhost));
        $this->assertStringNotContainsString(' ssl;', $vhost);
        $this->assertStringNotContainsString('ssl_certificate', $vhost);
    }

    public function test_with_a_certificate_the_tls_server_is_still_rendered(): void
    {
        $vhost = $this->render([]);

        $this->assertSame('', $this->outsideServerBlocks($vhost));
        $this->assertSame(2, $this->serverCount($vhost));
        $this->assertStringContainsString('ssl_certificate /tmp/shop.pem;', $vhost);
    }

    public function test_behind_an_edge_the_internal_server_is_still_rendered(): void
    {
        $vhost = $this->render([
            'edge_internal' => true,
            'internal_http_listen' => TestNetwork::LOOPBACK.':8080',
            'ssl_enabled' => false,
            'ssl_cert_pem_file' => null,
            'ssl_cert_key_file' => null,
        ]);

        $this->assertSame('', $this->outsideServerBlocks($vhost));
        $this->assertSame(1, $this->serverCount($vhost));
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8080;', $vhost);
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    private function render(array $vars): string
    {
        return Blade::render($this->file('templates/dind/virtualHost-nginx-proxy.blade.php'), $vars + [
            'user' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'relative_document_root' => '/shop.example.test/public_html',
            'proxy_http' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_https' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_extra' => [],
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
        ]);
    }

    /** What is left of the vhost once every top-level `server { … }` and every comment is taken out. */
    private function outsideServerBlocks(string $vhost): string
    {
        $vhost = (string) preg_replace('/#[^\n]*/', '', $vhost);
        $outside = '';
        $depth = 0;
        $length = strlen($vhost);
        for ($i = 0; $i < $length; $i++) {
            if ($depth === 0 && substr($vhost, $i, 6) === 'server' && preg_match('/\Gserver\s*\{/', $vhost, $m, 0, $i) === 1) {
                $i += strlen($m[0]) - 1;
                $depth = 1;

                continue;
            }
            $char = $vhost[$i];
            if ($depth > 0) {
                $depth += match ($char) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };

                continue;
            }
            $outside .= $char;
        }
        $this->assertSame(0, $depth, 'every server block is closed');

        return trim($outside);
    }

    private function serverCount(string $vhost): int
    {
        return preg_match_all('/^\s*server\s*\{/m', $vhost);
    }

    private function file(string $path): string
    {
        return (string) file_get_contents(dirname(base_path()).'/'.$path);
    }
}
