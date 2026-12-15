<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * nginx resolves a host name written in proxy_pass when it loads its config, and refuses to start when one does not
 * resolve. The nginx PHP webserver is first started on Docker's bridge, where the engine's *.palocal names do not
 * resolve, so a vhost naming phpMyAdmin that way kept the nginx choice from ever applying. Its vhost names no host
 * nginx must resolve at load; phpMyAdmin is still reached, resolved per request.
 */
class NginxVhostLoadsWithoutDnsTest extends TestCase
{
    private const PHPMYADMIN_HOST = 'phpmyadmin-users.shared-hosting.palocal';

    public function test_the_nginx_vhost_names_no_host_resolved_when_nginx_loads(): void
    {
        foreach ([false, true] as $ssl) {
            $vhost = $this->render($ssl);

            preg_match_all('/^\s*(?:proxy|fastcgi|uwsgi|scgi|grpc)_pass\s+(?:[a-z]+:\/\/)?([^\s;:\/]+)/m', $vhost, $matches);
            $this->assertNotSame([], $matches[1]);
            foreach ($matches[1] as $host) {
                $this->assertTrue(
                    str_starts_with($host, '$') || filter_var($host, FILTER_VALIDATE_IP) !== false,
                    "nginx resolves '{$host}' when it loads, and does not start where it cannot".($ssl ? ' (ssl)' : ''),
                );
            }
        }
    }

    public function test_phpmyadmin_is_still_proxied_with_a_resolver_for_its_name(): void
    {
        $vhost = $this->render(true);

        $blocks = $this->phpMyAdminBlocks($vhost);
        $this->assertCount(2, $blocks, 'one per server block');
        foreach ($blocks as $block) {
            $this->assertMatchesRegularExpression('/^\s*resolver '.preg_quote(TestNetwork::ENGINE_DNS_PROXY, '/').'\b/m', $block);
            $this->assertStringContainsString(self::PHPMYADMIN_HOST, $block);
            $this->assertMatchesRegularExpression('/^\s*proxy_pass http:\/\/\$\w+;/m', $block);
        }
    }

    private function render(bool $ssl): string
    {
        $path = dirname(base_path()).'/templates/virtualHost-nginx.blade.php';

        return Blade::render((string) file_get_contents($path), [
            'user' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'relative_document_root' => '/shop.example.test/public_html',
            'php_port' => 9000,
            'suspended' => false,
            'redirect_url' => null,
            'force_https_redirect' => false,
            'ssl_enabled' => $ssl,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
        ]);
    }

    /** @return list<string> the `location ^~ /phpmyadmin` bodies, braces balanced */
    private function phpMyAdminBlocks(string $vhost): array
    {
        $open = 'location ^~ /phpmyadmin {';
        $blocks = [];
        $offset = 0;
        while (($at = strpos($vhost, $open, $offset)) !== false) {
            $start = $at + strlen($open);
            $depth = 1;
            $i = $start;
            for (; $i < strlen($vhost); $i++) {
                if ($vhost[$i] === '{') {
                    $depth++;
                } elseif ($vhost[$i] === '}' && --$depth === 0) {
                    break;
                }
            }
            $blocks[] = substr($vhost, $start, $i - $start);
            $offset = $i;
        }

        return $blocks;
    }
}
