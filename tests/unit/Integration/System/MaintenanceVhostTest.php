<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\Support\TestNetwork;
use Tests\TestCase;

class MaintenanceVhostTest extends TestCase
{
    private const TEMPLATES = [
        'dind/virtualHost-nginx-proxy.blade.php',
        'virtualHost-nginx-proxy.blade.php',
    ];

    /**
     * @return array<string, mixed>
     */
    private function vars(bool $suspended = false, bool $maintenance = false): array
    {
        $vars = [
            'user' => 'shop',
            'userhost' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'suspended' => $suspended,
            'redirect_url' => null,
            'force_https_redirect' => false,
            'relative_document_root' => '/shop.example.test/public_html',
            'app_port' => 8000,
            'app_ssl_port' => 8000,
            'proxy_http' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_https' => ['host' => 'shop', 'port' => 8000, 'protocol' => 'http'],
            'proxy_extra' => [],
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
            'trusted_fronts' => [],
            'site_password_enabled' => false,
            'http_acme_challenges_enabled' => false,
        ];

        if ($maintenance) {
            $vars['maintenance'] = [
                'page' => '/maintenance/shop.html',
                'retry_after_seconds' => 180,
                'bypass_ips' => [TestNetwork::DOCUMENTATION_3.'/32'],
                'cookie' => 'abc123cookie',
                'geo_var' => 'pa_maint_geo_test',
            ];
        } else {
            $vars['maintenance'] = null;
        }

        return $vars;
    }

    private function render(string $template, array $vars): string
    {
        return Blade::render($this->source($template), $vars);
    }

    private function source(string $template): string
    {
        return (string) file_get_contents(dirname(base_path()).'/templates/'.$template);
    }

    /** The template with every maintenance block cut out, nested directives included. */
    private function withoutMaintenance(string $source): string
    {
        $kept = [];
        $depth = 0;
        foreach (explode("\n", $source) as $line) {
            if ($depth === 0 && str_starts_with($line, '@if (!empty($maintenance)')) {
                $depth = 1;

                continue;
            }
            if ($depth > 0) {
                $depth += str_starts_with(ltrim($line), '@if') ? 1 : 0;
                $depth -= str_starts_with(ltrim($line), '@endif') ? 1 : 0;

                continue;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    public function test_maintenance_answers_503_with_the_page_retry_after_and_bypasses(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vhost = $this->render($template, $this->vars(maintenance: true));

            $this->assertSame(2, substr_count($vhost, 'error_page 503 /maintenance/shop.html;'), $template);
            $this->assertSame(2, substr_count(
                preg_replace('/\s+/', ' ', $vhost),
                'root /opt/panelalpha/shared-hosting/webserver-config; add_header Retry-After 180 always; }'
            ), $template);
            $this->assertSame(1, substr_count($vhost, 'geo $pa_maint_geo_test {'), $template);
            $this->assertSame(2, substr_count($vhost, 'if ($cookie_pa_maintenance_bypass = "abc123cookie")'), $template);
            $this->assertSame(2, substr_count($vhost, 'if ($arg_pa_bypass = "abc123cookie")'), $template);
            $this->assertLessThan(strpos($vhost, 'proxy_pass'), strpos($vhost, '$pa_maintenance_block'), $template);
        }
    }

    public function test_maintenance_off_renders_exactly_as_a_vhost_without_it(): void
    {
        foreach (self::TEMPLATES as $template) {
            $withNull = $this->render($template, $this->vars());
            $withoutKey = $this->vars();
            unset($withoutKey['maintenance']);

            $this->assertSame($withNull, $this->render($template, $withoutKey), $template);
            $this->assertStringNotContainsString('$pa_maintenance_block', $withNull, $template);
            $this->assertSame(
                Blade::render($this->withoutMaintenance($this->source($template)), $withoutKey),
                $withNull,
                $template
            );
        }
    }

    public function test_the_maintenance_cut_removes_every_maintenance_line(): void
    {
        foreach (self::TEMPLATES as $template) {
            $cut = $this->withoutMaintenance($this->source($template));

            $this->assertStringNotContainsString('maintenance', $cut, $template);
            $this->assertSame(substr_count($cut, '@if'), substr_count($cut, '@endif'), $template);
        }
    }

    public function test_suspension_keeps_precedence_over_maintenance(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vhost = $this->render($template, $this->vars(suspended: true, maintenance: true));

            $this->assertStringContainsString('/account-suspended.html', $vhost, $template);
            $this->assertStringNotContainsString('$pa_maintenance_block', $vhost, $template);
            $this->assertStringNotContainsString('/maintenance/shop.html', $vhost, $template);
        }
    }

    /** Behind an edge server the internal nginx-proxy's one loopback listener is what the visitor reaches. */
    public function test_behind_an_edge_server_the_internal_listener_answers_503(): void
    {
        $vars = $this->vars(maintenance: true);
        $vars['edge_internal'] = true;
        $vars['internal_http_listen'] = TestNetwork::LOOPBACK.':8099';
        $vars['ssl_enabled'] = false;
        $vhost = $this->render('dind/virtualHost-nginx-proxy.blade.php', $vars);

        $this->assertSame(1, substr_count($vhost, 'server {'));
        $this->assertSame(1, substr_count($vhost, 'error_page 503 /maintenance/shop.html;'));
        $this->assertSame(1, substr_count($vhost, 'geo $pa_maint_geo_test {'));
        $this->assertLessThan(strpos($vhost, 'proxy_pass'), strpos($vhost, 'if ($pa_maintenance_block)'));
    }

    public function test_a_window_without_bypass_addresses_renders_no_geo_block(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vars = $this->vars(maintenance: true);
            $vars['maintenance']['bypass_ips'] = [];
            $vars['maintenance']['geo_var'] = null;
            $vhost = $this->render($template, $vars);

            $this->assertStringNotContainsString('geo $', $vhost, $template);
            $this->assertStringContainsString('$pa_maintenance_block', $vhost, $template);
        }
    }

    /** A browser drops a Secure cookie set over plain HTTP, so only the TLS listener marks it Secure. */
    public function test_the_bypass_cookie_is_secure_only_where_tls_ends(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vhost = $this->render($template, $this->vars(maintenance: true));

            $this->assertSame(1, substr_count($vhost, 'HttpOnly; Secure; SameSite=Lax'), $template);
            $this->assertSame(1, substr_count($vhost, 'HttpOnly; SameSite=Lax'), $template);
        }

        $vars = $this->vars(maintenance: true);
        $vars['edge_internal'] = true;
        $vars['internal_http_listen'] = TestNetwork::LOOPBACK.':8099';
        $vars['ssl_enabled'] = false;
        $vhost = $this->render('dind/virtualHost-nginx-proxy.blade.php', $vars);

        $this->assertStringNotContainsString('Secure', $vhost);
    }

    public function test_an_extra_http_port_of_the_domain_answers_503_too(): void
    {
        $vars = $this->vars(maintenance: true);
        $vars['proxy_extra'] = [['listen_port' => 8080, 'host' => 'shop', 'port' => 9000, 'protocol' => 'http']];
        $vhost = $this->render('dind/virtualHost-nginx-proxy.blade.php', $vars);

        $this->assertSame(3, substr_count($vhost, 'error_page 503 /maintenance/shop.html;'));
        $extra = substr($vhost, (int) strpos($vhost, 'listen 8080;'));
        $this->assertLessThan(strpos($extra, 'proxy_pass'), strpos($extra, 'if ($pa_maintenance_block)'));
    }

    /**
     * The page location sits inside `location /` and took its auth_request: a visitor without the site password got a
     * bare 401, not the page. The bypass still leads to the site, and the site to its password.
     */
    public function test_the_maintenance_page_is_served_without_the_site_password(): void
    {
        foreach (self::TEMPLATES as $template) {
            $vars = $this->vars(maintenance: true);
            $vars['site_password_enabled'] = true;
            $vars['site_password_auth_request'] = "auth_request /_pa_site_auth;\n            error_page 401 = @pa_site_auth_fail;";
            $vars['site_password_locations'] = '';
            $vhost = preg_replace('/\s+/', ' ', $this->render($template, $vars));

            $this->assertSame(2, substr_count(
                $vhost,
                'location = /maintenance/shop.html { root /opt/panelalpha/shared-hosting/webserver-config; add_header Retry-After 180 always; auth_request off; }'
            ), $template);
            $this->assertSame(2, substr_count($vhost, 'auth_request /_pa_site_auth;'), $template);
        }

        $vars = $this->vars(maintenance: true);
        foreach (self::TEMPLATES as $template) {
            $this->assertStringNotContainsString('auth_request', $this->render($template, $vars), $template);
        }
    }
}
