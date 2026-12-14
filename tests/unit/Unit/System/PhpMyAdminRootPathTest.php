<?php

namespace Tests\Unit\System;

use PHPUnit\Framework\TestCase;

/**
 * Every vhost serves phpMyAdmin under /phpmyadmin/ and hands it the request with that prefix stripped, so phpMyAdmin
 * would read its own root as /, and its redirects (an unknown database, a lost session) leave /phpmyadmin/ for the
 * project's website, with a stray `?route=/`. Its config has to name the root the vhosts serve it under.
 */
class PhpMyAdminRootPathTest extends TestCase
{
    private const PREFIX = '/phpmyadmin/';

    /** Each vhost template that proxies phpMyAdmin, with how it strips the prefix. */
    private const TEMPLATES = [
        'dind/virtualHost-nginx-proxy.blade.php' => '#rewrite \^/phpmyadmin\(\.\*\) /\$1 break;#',
        'domain-nginx-proxy.conf' => '#rewrite \^/phpmyadmin\(\.\*\) /\$1 break;#',
        'virtualHost-nginx-proxy.blade.php' => '#rewrite \^/phpmyadmin\(\.\*\) /\$1 break;#',
        'virtualHost-nginx.blade.php' => '#rewrite \^/phpmyadmin\(\.\*\) /\$1 break;#',
        'virtualHost-apache.blade.php' => '#RewriteRule \^/phpmyadmin/\(\.\*\)\$ http://phpmyadmin-users\.shared-hosting\.palocal/\$1 \[P,L\]#',
        'virtualHostConfig-litespeed.blade.php' => '#RewriteRule \^/phpmyadmin/\(\.\*\)\$ http://\{\{ \$user \}\}-phpmyadmin/\$1 \[P,L\]#',
        'virtualHostConfig-openlitespeed.blade.php' => '#RewriteRule \^/phpmyadmin/\(\.\*\)\$ http://\{\{ \$user \}\}-phpmyadmin/\$1 \[P,L\]#',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    /** @return array<string, mixed> the `$cfg` the engine's config.user.inc.php sets */
    private static function config(): array
    {
        $cfg = [];
        (static function (string $file) use (&$cfg): void {
            include $file;
        })(self::root() . '/phpmyadmin-users/config.user.inc.php');

        return $cfg;
    }

    public function test_phpmyadmin_takes_the_prefix_the_vhosts_serve_it_under_for_its_root(): void
    {
        $uri = self::config()['PmaAbsoluteUri'] ?? null;

        $this->assertIsString($uri);
        $this->assertSame(self::PREFIX, parse_url($uri, PHP_URL_PATH));
    }

    /** A scheme would decide on its own whether phpMyAdmin thinks it is on https, and a host would pin one domain. */
    public function test_the_root_names_only_a_path_so_scheme_and_host_stay_the_requests(): void
    {
        $uri = (string) (self::config()['PmaAbsoluteUri'] ?? '');

        $this->assertNull(parse_url($uri, PHP_URL_SCHEME));
        $this->assertNull(parse_url($uri, PHP_URL_HOST));
    }

    public function test_every_vhost_that_proxies_phpmyadmin_strips_that_prefix_and_its_signon_cookie_lives_under_it(): void
    {
        foreach (self::TEMPLATES as $template => $stripping) {
            $vhost = (string) file_get_contents(self::root() . '/templates/' . $template);
            $this->assertMatchesRegularExpression($stripping, $vhost, $template);
        }

        $this->assertSame(self::PREFIX, self::config()['Servers'][1]['SignonCookieParams']['path'] ?? null);
    }
}
