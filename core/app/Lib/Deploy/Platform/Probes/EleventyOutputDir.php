<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\Runtime\NodeRuntime;

/**
 * Where Eleventy writes, without running it: the build script's `--output`, else the config's `dir.output` (v8.dev's
 * `dist`), else `_site`; the default when it is not a literal.
 */
final class EleventyOutputDir
{
    public const DEFAULT = '_site';

    /** Eleventy's own lookup order. */
    private const CONFIGS = [
        '.eleventy.js', 'eleventy.config.js', 'eleventy.config.mjs', 'eleventy.config.cjs',
        'eleventy.config.ts', 'eleventy.config.mts', 'eleventy.config.cts',
    ];

    private const CLI_OUTPUT = '/(?:@11ty\/)?eleventy\b[^&|;]*?--output(?:=|\s+)([\'"]?)([^\s\'"&|;]+)\1/';

    private const CONFIG_OUTPUT = '/\boutput\s*:\s*([\'"`])([^\'"`]+)\1/';

    public static function outputDir(string $projectDir, string $default = self::DEFAULT): string
    {
        $projectDir = rtrim($projectDir, '/');
        $dir = self::fromBuildScript($projectDir) ?? self::fromConfig($projectDir);

        return $dir === null ? $default : NodeRuntime::safeOutputDir($dir, $default);
    }

    private static function fromBuildScript(string $projectDir): ?string
    {
        $package = json_decode((string) AccountHomeRead::contents($projectDir.'/package.json'), true);
        $build = is_array($package) && is_string($package['scripts']['build'] ?? null) ? $package['scripts']['build'] : '';

        return preg_match(self::CLI_OUTPUT, $build, $m) === 1 ? $m[2] : null;
    }

    /** Only inside `dir: {...}`: `output` names other things too (a plugin's `outputPath`, a template's). */
    private static function fromConfig(string $projectDir): ?string
    {
        foreach (self::CONFIGS as $name) {
            $config = AccountHomeRead::contents($projectDir.'/'.$name);
            if (! is_string($config)) {
                continue;
            }

            return preg_match(self::CONFIG_OUTPUT, ConfigBlock::of($config, 'dir'), $m) === 1 ? $m[2] : null;
        }

        return null;
    }
}
