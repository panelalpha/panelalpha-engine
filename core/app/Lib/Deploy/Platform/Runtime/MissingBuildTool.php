<?php

namespace App\Lib\Deploy\Platform\Runtime;

/**
 * A host Node compile that died because the slim image lacks a program the full `node:<major>-bookworm` image
 * carries: a script or a dependency's postinstall ran git, curl, python3 or make, which no file names in advance.
 * The bun image has no full variant, so there the program is installed on top ({@see aptPackage()}).
 */
final class MissingBuildTool
{
    /** The programs the full image adds to the slim one that builds reach for. */
    private const TOOLS = 'git|curl|wget|python3|make|gcc|g\+\+|unzip|xz|bzip2|patch';

    /**
     * node-gyp reports a missing interpreter itself, in its own words and without a shell: a dependency's
     * install script (`node ./build.js` in deasync) runs it from Node, so no `command not found` is printed.
     *
     * @var list<string>
     */
    private const NODE_GYP_NO_PYTHON = [
        '~gyp ERR! find Python You need to install~',
        '~Could not find any Python installation to use~',
    ];

    /** The tool $failure says was not found, or null when it names none the full image carries. */
    public static function in(string $failure): ?string
    {
        $tools = self::TOOLS;
        $patterns = [
            "~(?:^|[\\s/])(?:[\\w.-]*\\.sh|sh|bash|dash)(?::\\s*(?:\\d+:|line \\d+:))?\\s*({$tools}):\\s*(?:command\\s+)?not found~m",
            "~\\bspawn(?:Sync)? ({$tools}) ENOENT\\b~",
            "~Couldn't find the binary ({$tools})\\b~",
            "~Executable not found in \\\$PATH:\\s*[\"']({$tools})[\"']~",
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $failure, $match) === 1) {
                return $match[1];
            }
        }

        foreach (self::NODE_GYP_NO_PYTHON as $pattern) {
            if (preg_match($pattern, $failure) === 1) {
                return 'python3';
            }
        }

        return null;
    }

    /** The Debian package that installs $tool, as named by {@see in()}. */
    public static function aptPackage(string $tool): string
    {
        return match ($tool) {
            'xz' => 'xz-utils',
            default => $tool,
        };
    }
}
