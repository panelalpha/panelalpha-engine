<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;

/**
 * Where VitePress writes, without running it: `.vitepress/dist` under the site's root, which is the directory the build
 * script's `vitepress build <dir>` names, else the root itself when it holds `.vitepress`, else `docs`.
 */
final class VitePressOutputDir
{
    private const OUTPUT = '.vitepress/dist';

    private const DOCS = 'docs';

    private const BUILD_ROOT = '/\bvitepress\s+build\s+(?!-)([\'"]?)([^\s\'"&|;]+)\1/';

    public static function outputDir(string $projectDir): string
    {
        $projectDir = rtrim($projectDir, '/');
        $root = self::fromBuildScript($projectDir)
            ?? (is_dir($projectDir.'/.vitepress') ? '.' : self::DOCS);
        $root = trim($root, '/');

        return NodeRuntime::safeOutputDir(
            $root === '' || $root === '.' ? self::OUTPUT : $root.'/'.self::OUTPUT,
            self::OUTPUT
        );
    }

    private static function fromBuildScript(string $projectDir): ?string
    {
        $package = json_decode((string) AccountHomeRead::contents($projectDir.'/package.json'), true);
        $build = is_array($package) && is_string($package['scripts']['build'] ?? null) ? $package['scripts']['build'] : '';

        return preg_match(self::BUILD_ROOT, $build, $m) === 1 ? $m[2] : null;
    }
}
