<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * Where adapter-static writes the site, without running the build: the literal `pages` it is given, else `build`; and
 * whether it writes a `fallback` page for the routes it did not prerender.
 */
final class SvelteKitOutputDir
{
    private const STATIC_ADAPTER = 'static';

    private const FALLBACK = '/\bfallback\s*:/';

    private const LITERAL_FALLBACK = '/\bfallback\s*:\s*([\'"`])([^\'"`$]+)\1/';

    public static function outputDir(string $projectDir, string $default = 'build'): string
    {
        $config = self::staticAdapterConfig($projectDir);

        return $config === null ? $default : (self::pages($config) ?? $default);
    }

    /** Whether adapter-static is given a fallback page; null when the config uses another adapter or computes one. */
    public static function writesFallback(string $projectDir): ?bool
    {
        $config = self::staticAdapterConfig($projectDir);
        if ($config === null) {
            return null;
        }
        $code = JsConfigText::withoutComments($config);
        if (preg_match(self::FALLBACK, $code) !== 1) {
            return false;
        }

        return preg_match(self::LITERAL_FALLBACK, $code) === 1 ? true : null;
    }

    /** The literal `fallback` page adapter-static is given, e.g. `200.html`; null when it is given none or computes one. */
    public static function fallbackPage(string $projectDir): ?string
    {
        $config = self::staticAdapterConfig($projectDir);
        if ($config === null || preg_match(self::LITERAL_FALLBACK, JsConfigText::withoutComments($config), $match) !== 1) {
            return null;
        }

        return trim($match[2]);
    }

    /** The text of the config that imports adapter-static; null when none does. */
    private static function staticAdapterConfig(string $projectDir): ?string
    {
        $context = ProjectContext::at($projectDir);
        $configured = SvelteKitAdapter::configuredIn($context);
        if ($configured === null || $configured['adapter'] !== self::STATIC_ADAPTER) {
            return null;
        }

        return (string) $context->contents($configured['file']);
    }

    /** A literal, project-relative `pages` option, or null. */
    private static function pages(string $config): ?string
    {
        $config = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $config);
        if (preg_match('/\bpages\s*:\s*([\'"`])([^\'"`$]+)\1/', $config, $m) !== 1 || str_starts_with($m[2], '/')) {
            return null;
        }
        $dir = trim((string) preg_replace('#^(?:\./)+#', '', $m[2]), '/');

        return $dir === '' || $dir === '.' || str_contains($dir, '..') ? null : $dir;
    }
}
