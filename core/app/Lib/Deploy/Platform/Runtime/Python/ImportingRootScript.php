<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * The root script an app framework with its own launcher (`streamlit run`, `chainlit run`) is started from: the framework's
 * default name when that script imports it, otherwise only the one root script importing it, as a page of helpers importing
 * it too is a guess. Tooling and tests are not candidates.
 */
final class ImportingRootScript
{
    public static function find(string $projectDir, string $module, ?string $defaultName = null): ?string
    {
        $scripts = self::importing(rtrim($projectDir, '/'), $module);
        if ($defaultName !== null && in_array($defaultName, $scripts, true)) {
            return $defaultName;
        }

        return count($scripts) === 1 ? $scripts[0] : null;
    }

    /** @return list<string> */
    private static function importing(string $projectDir, string $module): array
    {
        $import = '/^[ \t]*(?:import[ \t]+'.preg_quote($module, '/').'\b|from[ \t]+'.preg_quote($module, '/').'\b)/m';

        return array_keys(array_filter(
            self::contents($projectDir),
            static fn (string $contents): bool => preg_match($import, $contents) === 1
        ));
    }

    /** @return array<string, string> the readable root scripts by file name, tooling and tests left out */
    public static function contents(string $projectDir): array
    {
        $scripts = [];
        foreach (ProjectContext::entries($projectDir) as $entry) {
            if (! str_ends_with($entry, '.py') || ! is_file($projectDir.'/'.$entry) || self::isTooling($entry)) {
                continue;
            }
            $contents = AccountHomeRead::contents($projectDir.'/'.$entry);
            if (is_string($contents)) {
                $scripts[$entry] = $contents;
            }
        }

        return $scripts;
    }

    private static function isTooling(string $name): bool
    {
        return preg_match('/^(?:test_.*|.*_test|conftest|setup|noxfile)\.py$/i', $name) === 1;
    }
}
