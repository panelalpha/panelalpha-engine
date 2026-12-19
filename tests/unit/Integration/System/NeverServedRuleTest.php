<?php

namespace Tests\Integration\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Logs, database dumps, backups and the per-domain .user.ini in a document root are never served, by every webserver
 * template that carries the rule, whatever dots the name ends in: `secret.sql.` is a file of its own on Linux. So are
 * .env files, VCS folders and editor leftovers, which hold secrets, and copies of wp-config.php and of SQL dumps under
 * any suffix; the ACME challenge path and plain archives still serve.
 */
class NeverServedRuleTest extends TestCase
{
    private const TEMPLATES = [
        'virtualHost-nginx-proxy.blade.php',
        'virtualHost-nginx.blade.php',
        'virtualHost-apache.blade.php',
        'virtualHostConfig-litespeed.blade.php',
        'virtualHostConfig-openlitespeed.blade.php',
    ];

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        return array_combine(self::TEMPLATES, array_map(static fn (string $template): array => [$template], self::TEMPLATES));
    }

    #[DataProvider('templates')]
    public function test_a_name_ending_in_dots_is_never_served_either(string $template): void
    {
        $patterns = self::patternsIn($template);
        $this->assertNotSame([], $patterns, "{$template} carries the never-served rule");

        foreach ($patterns as $pattern) {
            foreach (['/secret.sql', '/secret.sql.', '/secret.SQL.', '/secret.sql..', '/dump/backup.sql.gz.', '/wp-content/debug.log.', '/old.bak.', '/.user.ini.'] as $path) {
                $this->assertSame(1, preg_match($pattern, $path), "{$template}: {$pattern} serves {$path}");
            }
            foreach (['/secret.sqlite', '/catalog', '/blog/', '/user.ini', '/index.php', '/debug.log/page'] as $path) {
                $this->assertSame(0, preg_match($pattern, $path), "{$template}: {$pattern} refuses {$path}");
            }
        }
    }

    #[DataProvider('templates')]
    public function test_secrets_and_editor_leftovers_are_never_served(string $template): void
    {
        $patterns = self::patternsIn($template);
        $this->assertNotSame([], $patterns, "{$template} carries the never-served rule");

        foreach ($patterns as $pattern) {
            foreach ([
                '/.env', '/.env.local', '/.env.production', '/.ENV', '/app/.env', '/.env.',
                '/.git', '/.git/config', '/.git/HEAD', '/.git/objects/ab/cdef', '/.svn/entries', '/.hg/store/data',
                '/wp-config.php~', '/wp-config.php.save', '/wp-config.php.orig', '/.wp-config.php.swp', '/.index.php.swo',
            ] as $path) {
                $this->assertSame(1, preg_match($pattern, $path), "{$template}: {$pattern} serves {$path}");
            }
            foreach ([
                '/.well-known/acme-challenge/Xy-9_token', '/.well-known/security.txt', '/environment.php', '/.environment',
                '/envelope.png', '/assets/git/logo.svg', '/.github/funding.yml', '/blog/original-post', '/~user/', '/css/app.css',
            ] as $path) {
                $this->assertSame(0, preg_match($pattern, $path), "{$template}: {$pattern} refuses {$path}");
            }
        }
    }

    #[DataProvider('templates')]
    public function test_copies_of_wp_config_and_of_sql_dumps_are_never_served(string $template): void
    {
        $patterns = self::patternsIn($template);
        $this->assertNotSame([], $patterns, "{$template} carries the never-served rule");

        foreach ($patterns as $pattern) {
            foreach ([
                '/wp-config.php.old', '/wp-config.php.bkp', '/wp-config.php.1', '/wp-config.php.2', '/blog/wp-config.php.old',
                '/WP-CONFIG.PHP.OLD', '/wp-config.php-backup', '/wp-config.php_old', '/wp-config.php.txt',
                '/dump.sql.zip', '/dump.sql.bak2', '/dump.sql.bz2', '/backup/site.sql.tar.gz', '/DUMP.SQL.ZIP',
            ] as $path) {
                $this->assertSame(1, preg_match($pattern, $path), "{$template}: {$pattern} serves {$path}");
            }
            foreach ([
                '/wp-config.php', '/blog/wp-config.php', '/wp-config-sample.php', '/backup.zip', '/backup.tar.gz',
                '/db.sqlite', '/site.sqlite3', '/wp-config.php/', '/mysql.svg',
            ] as $path) {
                $this->assertSame(0, preg_match($pattern, $path), "{$template}: {$pattern} refuses {$path}");
            }
        }
    }

    /** nginx reads no .htaccess, and nothing else in its vhost denies it, so the rule must: the others deny .ht* themselves. */
    public function test_nginx_never_serves_htaccess_or_htpasswd(): void
    {
        $patterns = self::patternsIn('virtualHost-nginx.blade.php');
        $this->assertCount(2, $patterns, 'the plain and the TLS server both carry the rule');

        foreach ($patterns as $pattern) {
            foreach (['/.htaccess', '/.htpasswd', '/.htgroups', '/blog/.htaccess', '/.HTACCESS', '/.htaccess.', '/protected/.htpasswd'] as $path) {
                $this->assertSame(1, preg_match($pattern, $path), "{$pattern} serves {$path}");
            }
            foreach (['/index.html', '/page.htm', '/html/', '/htaccess-guide/', '/docs/ht.txt', '/.well-known/acme-challenge/ht-token'] as $path) {
                $this->assertSame(0, preg_match($pattern, $path), "{$pattern} refuses {$path}");
            }
        }
    }

    /** @return list<string> each never-served rule of $template, as a case-insensitive PCRE */
    private static function patternsIn(string $template): array
    {
        $text = (string) file_get_contents(dirname(__DIR__, 4).'/templates/'.$template);
        preg_match_all(
            '/^\s*(?:location ~\* (?<nginx>\S+) \{|RedirectMatch 404 "\(\?i\)(?<apache>[^"]+)"|RewriteRule (?<rewrite>\S+) - \[NC,R=404,L\])$/m',
            $text,
            $matches,
            PREG_SET_ORDER,
        );

        $patterns = [];
        foreach ($matches as $match) {
            $regex = ($match['nginx'] ?? '') ?: (($match['apache'] ?? '') ?: ($match['rewrite'] ?? ''));
            if (str_contains($regex, 'sql')) {
                $patterns[] = '#'.$regex.'#i';
            }
        }

        return $patterns;
    }
}
