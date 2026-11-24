<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * Where adapter-static writes the site, without running the build: the literal `pages` it is given, else `build`.
 */
final class SvelteKitOutputDir
{
    private const STATIC_ADAPTER = 'static';

    public static function outputDir(string $projectDir, string $default = 'build'): string
    {
        $context = ProjectContext::at($projectDir);
        $configured = SvelteKitAdapter::configuredIn($context);
        if ($configured === null || $configured['adapter'] !== self::STATIC_ADAPTER) {
            return $default;
        }

        return self::pages((string) $context->contents($configured['file'])) ?? $default;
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
