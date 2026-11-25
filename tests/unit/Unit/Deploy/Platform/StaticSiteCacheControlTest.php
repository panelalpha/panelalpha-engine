<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every static nginx config tells the browser how long to keep an answer: a hashed asset a year, any other asset a
 * week, a page never without asking again. The map is read back out of the rendered config and applied the way nginx
 * applies one, first matching regex wins, so the test checks the patterns nginx is given and not a copy of them.
 */
class StaticSiteCacheControlTest extends TestCase
{
    private const YEAR = 'public, max-age=31536000, immutable';

    private const WEEK = 'public, max-age=604800';

    private const REVALIDATE = 'no-cache';

    /** @return array<string, array{string}> */
    public static function configs(): array
    {
        return [
            'site of documents' => [NginxConfig::site('home.html')],
            'single-page app' => [NginxConfig::contents()],
            'Next.js export' => [NginxConfig::nextExport('/docs')],
        ];
    }

    #[DataProvider('configs')]
    public function test_the_policy_is_set_at_http_level_ahead_of_the_server(string $conf): void
    {
        $server = strpos($conf, 'server {');

        $this->assertNotFalse($server);
        $this->assertLessThan($server, strpos($conf, 'map $uri $panelalpha_cache_control {'));
        $this->assertLessThan($server, strpos($conf, 'add_header Cache-Control $panelalpha_cache_control;'));
        $this->assertSame(1, substr_count($conf, 'add_header'), 'a location with its own add_header would drop the inherited one');
    }

    #[DataProvider('configs')]
    public function test_the_rendered_config_has_balanced_braces_and_quotes(string $conf): void
    {
        $unquoted = (string) preg_replace('/"[^"\n]*"/', '""', $conf);

        $this->assertSame(substr_count($unquoted, '{'), substr_count($unquoted, '}'));
        $this->assertSame(0, substr_count($unquoted, '"') % 2);
    }

    /** @return array<string, array{string, string}> */
    public static function uris(): array
    {
        return [
            'Vite chunk' => ['/assets/index-C3fGx9kq.js', self::YEAR],
            'Vite stylesheet' => ['/assets/index-B7aZ_k2Q.css', self::YEAR],
            'Astro asset' => ['/_astro/hero.BkC7n0Xs.webp', self::YEAR],
            'Angular bundle' => ['/main-2JOHHC2M.js', self::YEAR],
            'CRA bundle' => ['/static/js/main.3f2a1b9c.js', self::YEAR],
            'Gatsby bundle' => ['/app-6d4f3c8a1b2e3f4a5b6c.js', self::YEAR],
            'Next.js static chunk' => ['/_next/static/chunks/pages/index.js', self::YEAR],
            'plain stylesheet' => ['/css/style.css', self::WEEK],
            'plain script' => ['/js/jquery.min.js', self::WEEK],
            'image named in words' => ['/img/header-background.png', self::WEEK],
            'date-stamped photo' => ['/photos/IMG-20240115.jpg', self::WEEK],
            'upper-case extension' => ['/img/Logo.PNG', self::WEEK],
            'web font' => ['/fonts/inter.woff2', self::WEEK],
            'front page' => ['/index.html', self::REVALIDATE],
            'a page' => ['/about/index.html', self::REVALIDATE],
            'hashed-looking page' => ['/post-3f2a1b9c.html', self::REVALIDATE],
            'feed' => ['/feed.xml', self::REVALIDATE],
            'manifest' => ['/site.webmanifest', self::REVALIDATE],
        ];
    }

    #[DataProvider('uris')]
    public function test_each_kind_of_file_is_kept_as_long_as_it_can_be(string $uri, string $expected): void
    {
        $this->assertSame($expected, self::mapped(NginxConfig::site(null), $uri));
    }

    private static function mapped(string $conf, string $uri): string
    {
        preg_match('/map \$uri \$panelalpha_cache_control \{(.*?)\n\}/s', $conf, $block);
        preg_match_all('/^\s*("[^"]*"|default)\s+"([^"]*)";$/m', $block[1] ?? '', $entries, PREG_SET_ORDER);

        $default = null;
        foreach ($entries as [, $key, $value]) {
            if ($key === 'default') {
                $default = $value;

                continue;
            }
            if (preg_match(self::pcre(trim($key, '"')), $uri) === 1) {
                return $value;
            }
        }

        return (string) $default;
    }

    private static function pcre(string $nginxRegex): string
    {
        $caseless = str_starts_with($nginxRegex, '~*');
        $pattern = substr($nginxRegex, $caseless ? 2 : 1);

        return '#'.str_replace('#', '\#', $pattern).'#'.($caseless ? 'i' : '');
    }
}
