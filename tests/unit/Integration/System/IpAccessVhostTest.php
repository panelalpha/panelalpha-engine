<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A project's IP rules sit in every server block of its vhost, while the ACME challenge and the error pages stay
 * open to everyone: a certificate keeps renewing, and a refused visitor gets the project's 403 page.
 */
class IpAccessVhostTest extends TestCase
{
    private const TEMPLATES = ['dind/virtualHost-nginx-proxy.blade.php', 'virtualHost-nginx-proxy.blade.php'];


    public function test_every_server_block_carries_the_rules_in_order(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vhost = $this->render($template, true);
            $servers = $this->serverBlocks($vhost);

            $this->assertCount(2, $servers, $template);
            foreach ($servers as $server) {
                $this->assertMatchesRegularExpression(
                    '/^\s*'.preg_quote($this->directives()[0], '/').'\n\s*'.preg_quote($this->directives()[1], '/').'\n\s*deny all;$/m',
                    $server,
                    $template,
                );
            }
        }
    }

    public function test_the_acme_challenge_and_the_error_pages_stay_open(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vhost = $this->render($template, true);

            preg_match('/location \^~ \/\.well-known\/acme-challenge\/ \{(.*?)\}/s', $vhost, $acme);
            $this->assertStringContainsString('allow all;', $acme[1] ?? '', $template);

            preg_match_all('/location \/shop-error-pages\/ \{(.*?)\}/s', $vhost, $errorPages);
            $this->assertCount(2, $errorPages[1], $template);
            foreach ($errorPages[1] as $block) {
                $this->assertStringContainsString('allow all;', $block, $template);
            }
        }
    }

    public function test_a_project_without_rules_gets_no_access_directive(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vhost = $this->render($template, false);

            $this->assertDoesNotMatchRegularExpression('/^\s*(allow|deny) (all|\d)/m', $vhost, $template);
        }
    }

    public function test_the_extra_port_servers_of_a_container_project_carry_the_rules_too(): void
    {
        $vhost = $this->render('dind/virtualHost-nginx-proxy.blade.php', true, [['listen_port' => 3001, 'host' => 'shop', 'port' => 3001, 'protocol' => 'http']]);

        $this->assertCount(3, $this->serverBlocks($vhost));
        $this->assertSame(3, preg_match_all('/^\s*deny all;$/m', $vhost));
    }

    /** @return list<string> */
    private function directives(): array
    {
        return ['deny '.TestNetwork::public2(9).';', 'allow '.TestNetwork::prefix(TestNetwork::public2(9), 24).';', 'deny all;'];
    }

    /** @return list<string> */
    private function serverBlocks(string $vhost): array
    {
        $parts = preg_split('/^\s*server \{$/m', $vhost) ?: [];
        array_shift($parts);

        return array_values($parts);
    }

    /** @param  list<array<string, mixed>>  $extra */
    private function render(string $template, bool $rules, array $extra = []): string
    {
        return Blade::render((string) file_get_contents(dirname(base_path()).'/templates/'.$template), [
            'user' => 'shop',
            'userhost' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'suspended' => false,
            'redirect_url' => null,
            'force_https_redirect' => false,
            'relative_document_root' => '/shop.example.test/public_html',
            'app_port' => 8000,
            'app_ssl_port' => 8000,
            'proxy_http' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_https' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_extra' => $extra,
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
            'trusted_fronts' => [],
            'http_acme_challenges_enabled' => true,
            'http_acme_challenges_dir' => '/tmp/acme',
            'ip_access_enabled' => $rules,
            'ip_access_directives' => $rules ? $this->directives() : [],
        ]);
    }
}
