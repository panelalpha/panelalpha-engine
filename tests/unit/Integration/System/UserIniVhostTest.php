<?php

namespace Tests\Integration\System;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * The .user.ini a domain's PHP settings are written to sits in its document root, and so do the logs, database dumps
 * and backups a site or a plugin leaves there (WordPress's wp-content/debug.log); no server block of the site serves them.
 */
class UserIniVhostTest extends TestCase
{
    /** @return array<string, mixed> */
    private function vars(): array
    {
        return [
            'user' => 'shop',
            'domain' => 'shop.example.test',
            'aliases' => [],
            'ips_v4' => [],
            'ips_v6' => [],
            'suspended' => false,
            'redirect_url' => null,
            'force_https_redirect' => false,
            'app_port' => 8000,
            'app_ssl_port' => 8000,
            'ssl_enabled' => true,
            'ssl_cert_pem_file' => '/tmp/shop.pem',
            'ssl_cert_key_file' => '/tmp/shop.key',
            'trusted_fronts' => [],
            'site_password_enabled' => false,
            'http_acme_challenges_enabled' => false,
        ];
    }

    public function test_every_server_block_answers_404_for_a_user_ini(): void
    {
        $path = dirname(base_path()).'/templates/virtualHost-nginx-proxy.blade.php';
        $vhost = Blade::render((string) file_get_contents($path), $this->vars());

        $servers = preg_split('/^\s*server \{/m', $vhost, -1, PREG_SPLIT_NO_EMPTY);
        $this->assertIsArray($servers);
        $this->assertCount(2, $servers);
        foreach ($servers as $i => $server) {
            $this->assertStringContainsString(
                'location ~* (?:\\.(?:log|sql|bak|save|orig|swp|swo)|\\.sql\\.[^/]+|/wp-config\\.php[^/]+|[^/]~|/\\.user\\.ini|/\\.env(?:[._-][^/]*)?|/\\.(?:git|svn|hg)(?:/.*)?)\\.*$ { return 404; }',
                (string) preg_replace('/\s+/', ' ', $server),
                "server block {$i} serves .user.ini or a log",
            );
        }
    }
}
