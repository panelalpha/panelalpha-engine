<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * What the host's nginx-proxy front does to a request and its answer on the way through: the Force HTTPS redirect, the
 * forwarding headers the app is given, and an absolute redirect the app builds from its own address.
 */
class FrontVhostRequestEdgeTest extends TestCase
{
    public function test_forcing_https_keeps_the_method_and_body_of_the_request(): void
    {
        [$classicHttp] = $this->blocks($this->renderClassic(['force_https_redirect' => true]));
        [$dindHttp] = $this->blocks($this->renderDind(['force_https_redirect' => true]));

        $this->assertStringContainsString('return 308 https://$host$request_uri;', $classicHttp);
        $this->assertStringContainsString('return 308 https://$host$request_uri;', $dindHttp);
    }

    public function test_a_forwarded_header_the_client_sent_is_not_passed_to_the_app(): void
    {
        [$classicHttp, $classicHttps] = $this->blocks($this->renderClassic([]));
        [$dindHttp, $dindHttps, $dindExtra] = $this->blocks($this->renderDind([]));

        foreach ([$classicHttp, $classicHttps, $dindHttp, $dindHttps, $dindExtra] as $block) {
            $this->assertStringContainsString('proxy_set_header Forwarded "";', $block);
        }
        $this->assertStringContainsString('grpc_set_header Forwarded "";', $dindHttps);
    }

    public function test_a_redirect_to_the_apps_own_address_is_made_relative(): void
    {
        [$http, $https, $extra] = $this->blocks($this->renderDind([]));

        foreach ([[$http, 8000], [$https, 8000], [$extra, 3000]] as [$block, $port]) {
            foreach (['localhost', TestNetwork::LOOPBACK, '[::1]', 'shop'] as $internal) {
                $this->assertStringContainsString("proxy_redirect http://{$internal}:{$port}/ /;", $block);
            }
        }
    }

    /** @return list<string> each server block: :80, the TLS one, then any extra listener */
    private function blocks(string $vhost): array
    {
        $parts = preg_split('/^\s*server \{/m', $vhost) ?: [];
        array_shift($parts);

        return array_values($parts);
    }

    /** @param array<string, mixed> $vars */
    private function renderClassic(array $vars): string
    {
        return Blade::render($this->template('virtualHost-nginx-proxy.blade.php'), $vars + [
            'user' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'suspended' => false,
            'relative_document_root' => '/shop.example.test/public_html',
            'app_port' => 8000,
            'app_ssl_port' => 8000,
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
        ]);
    }

    /** @param array<string, mixed> $vars */
    private function renderDind(array $vars): string
    {
        return Blade::render($this->template('dind/virtualHost-nginx-proxy.blade.php'), $vars + [
            'user' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'relative_document_root' => '/shop.example.test/public_html',
            'proxy_http' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_https' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_extra' => [['listen_port' => 3001, 'host' => 'shop', 'port' => 3000, 'protocol' => 'http']],
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
        ]);
    }

    private function template(string $path): string
    {
        return (string) file_get_contents(dirname(base_path()).'/templates/'.$path);
    }
}
