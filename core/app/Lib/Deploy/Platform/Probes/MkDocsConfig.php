<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;

/**
 * What an MkDocs site's own config says, read without running MkDocs: which file it is, where `mkdocs build` writes
 * (`site_dir`, `site` unless it says otherwise) and which plugins the site loads.
 */
final class MkDocsConfig
{
    /** The names MkDocs looks for, in its own order. */
    public const FILES = ['mkdocs.yml', 'mkdocs.yaml'];

    public const DEFAULT_SITE_DIR = 'site';

    private const SITE_DIR = '/^site_dir[ \t]*:[ \t]*([\'"]?)([^\'"#\r\n]+?)\1[ \t]*(?:#.*)?$/m';

    /** The config file's name, or null when the directory holds none. */
    public static function fileName(string $projectDir): ?string
    {
        foreach (self::FILES as $name) {
            if (is_file(rtrim($projectDir, '/').'/'.$name)) {
                return $name;
            }
        }

        return null;
    }

    public static function siteDir(string $projectDir): string
    {
        $declared = preg_match(self::SITE_DIR, self::contents($projectDir), $m) === 1 ? trim($m[2]) : '';

        return NodeRuntime::safeOutputDir($declared === '' ? self::DEFAULT_SITE_DIR : $declared, self::DEFAULT_SITE_DIR);
    }

    /** Whether the site loads $plugin, as an entry of a `plugins:` list, configured or not. */
    public static function usesPlugin(string $projectDir, string $plugin): bool
    {
        return preg_match('/^[ \t]*-[ \t]*[\'"]?'.preg_quote($plugin, '/').'[\'"]?[ \t]*(?::|$)/m', self::contents($projectDir)) === 1;
    }

    private static function contents(string $projectDir): string
    {
        $file = self::fileName($projectDir);

        return $file === null ? '' : (string) AccountHomeRead::contents(rtrim($projectDir, '/').'/'.$file);
    }
}
