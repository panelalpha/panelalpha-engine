<?php

namespace Tests\Integration\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Logs, database dumps, backups and the per-domain .user.ini in a document root are never served, by every webserver
 * template that carries the rule, whatever dots the name ends in: `secret.sql.` is a file of its own on Linux.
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
                $patterns[] = '~'.$regex.'~i';
            }
        }

        return $patterns;
    }
}
