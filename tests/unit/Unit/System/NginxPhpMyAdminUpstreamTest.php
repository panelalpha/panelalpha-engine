<?php

namespace Tests\Unit\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * nginx resolves a host name written in proxy_pass when it loads, and refuses the whole config when that name does not
 * resolve. phpMyAdmin is not always up when a webserver is loaded or switched, so every nginx vhost reaches it through
 * a variable set next to a resolver, and nginx resolves it per request.
 */
class NginxPhpMyAdminUpstreamTest extends TestCase
{
    private const PHPMYADMIN_HOST = 'phpmyadmin-users.shared-hosting.palocal';

    /** @return array<string, array{string}> */
    public static function nginxTemplates(): array
    {
        $root = dirname(__DIR__, 4).'/templates';
        $cases = [];
        foreach ([...glob($root.'/*nginx*') ?: [], ...glob($root.'/dind/*nginx*') ?: []] as $path) {
            $cases[substr($path, strlen($root) + 1)] = [$path];
        }

        return $cases;
    }

    #[DataProvider('nginxTemplates')]
    public function test_no_nginx_template_proxies_phpmyadmin_by_a_name_resolved_at_load(string $path): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '#^\s*proxy_pass\s+https?://'.preg_quote(self::PHPMYADMIN_HOST, '#').'#m',
            (string) file_get_contents($path),
        );
    }

    #[DataProvider('nginxTemplates')]
    public function test_the_phpmyadmin_name_is_set_right_after_a_resolver(string $path): void
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lines as $i => $line) {
            if (preg_match('#^\s*set \$\w+ '.preg_quote(self::PHPMYADMIN_HOST, '#').';#', $line) === 1) {
                $this->assertMatchesRegularExpression('#^\s*resolver \S+#', $lines[$i - 1] ?? '', basename($path).':'.($i + 1));
            }
        }

        $this->addToAssertionCount(1);
    }
}
