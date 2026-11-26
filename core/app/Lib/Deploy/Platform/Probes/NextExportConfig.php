<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\AccountHomeRead;

/**
 * What a next.config sets for every build, read without running it ({@see JsConfigText}): a key under a condition
 * applies only when it holds, one nested under another key is not Next's own, and a commented one never applies.
 */
final class NextExportConfig
{
    private const EXPORT = '/(?:\boutput|([\'"])output\1)\s*:\s*[\'"]export[\'"]/';

    private const STANDALONE = '/(?:\boutput|([\'"])output\1)\s*:\s*[\'"]standalone[\'"]/';

    /** A tracing root moves the standalone server below `.next/standalone` to wherever the app sits under that root. */
    private const TRACING_ROOT = '/\boutputFileTracingRoot\b/';

    /** A literal one-segment `distDir`, which Next.js 13.4+ writes an `output: "export"` build to instead of `out`. */
    private const DIST_DIR = '/(?:\bdistDir|([\'"])distDir\1)\s*:\s*[\'"](?:\.\/)?([A-Za-z0-9_][A-Za-z0-9._-]*)\/?[\'"]/';

    private const DEFAULT_DIST_DIR = '.next';

    private const BASE_PATH = '/(?:\bbasePath|([\'"])basePath\1)\s*:\s*[\'"](\/[A-Za-z0-9._~\/-]*)[\'"]/';

    /** The names Next.js loads, in its order; `next.config.example.js` and the like are not the config. */
    private const FILES = ['next.config.js', 'next.config.mjs', 'next.config.ts', 'next.config.mts', 'next.config.cjs'];

    /** The config Next.js would load from $dir; null when it has none. */
    public static function read(string $dir): ?string
    {
        foreach (self::FILES as $name) {
            $config = AccountHomeRead::contents(rtrim($dir, '/').'/'.$name);
            if (is_string($config)) {
                return $config;
            }
        }

        return null;
    }

    public static function exportsUnconditionally(string $config): bool
    {
        return JsConfigText::of($config)->ownMatches(self::EXPORT) !== [];
    }

    /** Whether every build writes a standalone server where Next.js puts it by default, under no tracing root of its own. */
    public static function buildsDefaultStandalone(string $config): bool
    {
        $text = JsConfigText::of($config);

        return $text->ownMatches(self::STANDALONE) !== [] && preg_match(self::TRACING_ROOT, $text->code) !== 1;
    }

    /** Where the build writes the export: the config's own `distDir` when it exports for every build, else $default. */
    public static function exportDirectory(string $config, string $default): string
    {
        $text = JsConfigText::of($config);
        if ($text->ownMatches(self::EXPORT) === []) {
            return $default;
        }
        $distDir = $text->ownMatches(self::DIST_DIR)[0][2] ?? self::DEFAULT_DIST_DIR;

        return $distDir === self::DEFAULT_DIST_DIR ? $default : $distDir;
    }

    /** A literal `basePath` that applies to every build, without its trailing slash; null for none or `/`. */
    public static function basePath(string $config): ?string
    {
        $path = rtrim((string) (JsConfigText::of($config)->ownMatches(self::BASE_PATH)[0][2] ?? ''), '/');

        return $path === '' || str_contains($path, '//') || str_contains($path, '/.') ? null : $path;
    }
}
