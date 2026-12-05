<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The nginx-proxy front sends a PHP hosting site to the shared PHP server behind it, over plain HTTP on loopback, on
 * both listeners; without one, to Apache in the account container as before.
 */
class NginxProxyPhpServerUpstreamTest extends TestCase
{
    public function test_a_shared_php_server_takes_both_listeners(): void
    {
        $vhost = $this->render(['php_server_upstream' => TestNetwork::LOOPBACK.':8098']);

        $this->assertSame(2, substr_count($vhost, 'proxy_pass http://'.TestNetwork::LOOPBACK.':8098;'));
        $this->assertStringNotContainsString('proxy_pass http://$userhost', $vhost);
        $this->assertStringNotContainsString('proxy_pass https://$userhost', $vhost);
        $this->assertSame(2, substr_count($vhost, 'proxy_set_header X-Forwarded-Proto $scheme;'));
        $this->assertSame(2, substr_count($vhost, 'proxy_set_header Host $host;'));
    }

    public function test_without_one_the_account_container_serves_the_site_as_before(): void
    {
        $vhost = $this->render(['php_server_upstream' => null]);

        $this->assertStringContainsString('proxy_pass http://$userhost:80;', $vhost);
        $this->assertStringContainsString('proxy_pass https://$userhost:443;', $vhost);
        $this->assertStringNotContainsString('8098', $vhost);
        $this->assertSame($this->render([]), $vhost);
    }

    /** @param array<string, mixed> $vars */
    private function render(array $vars): string
    {
        return Blade::render((string) file_get_contents(dirname(base_path()).'/templates/virtualHost-nginx-proxy.blade.php'), [
            'user' => 'alice',
            'domain' => 'alice.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'suspended' => false,
            'relative_document_root' => '/alice.test/public_html',
            'app_port' => 80,
            'app_ssl_port' => 443,
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/alice.pem',
            'ssl_cert_key_file' => '/tmp/alice.key',
            ...$vars,
        ]);
    }
}
