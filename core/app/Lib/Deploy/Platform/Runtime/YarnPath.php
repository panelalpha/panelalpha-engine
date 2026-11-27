<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\ProjectContext;

/**
 * The Yarn release a project's `.yarnrc` (`yarn-path`, Yarn 1) or `.yarnrc.yml` (`yarnPath`, Yarn 2+) hands every
 * `yarn` call to. Yarn runs that file with Node whether or not it exists, so one outside the checkout or missing from it
 * kills the build before the install starts; YARN_IGNORE_PATH makes both majors run the image's own Yarn instead.
 */
final class YarnPath
{
    public const IGNORE_ENV = 'YARN_IGNORE_PATH';

    /** Each file Yarn reads a release path from, with the key it reads. */
    public const RC_FILES = ['.yarnrc.yml' => 'yarnPath', '.yarnrc' => 'yarn-path'];

    /** The path $rcFile declares, as written; null when it declares none. */
    public static function declared(string $rcFile, string $contents): ?string
    {
        $pattern = $rcFile === '.yarnrc.yml'
            ? '/^yarnPath[ \t]*:[ \t]*(["\']?)([^"\'\r\n#]+?)\1[ \t]*(?:#.*)?$/m'
            : '/^[ \t]*(["\']?)yarn-path\1[ \t]+(["\']?)([^"\'\r\n]+?)\2[ \t]*$/m';
        if (preg_match($pattern, $contents, $m) !== 1) {
            return null;
        }
        $path = trim($rcFile === '.yarnrc.yml' ? $m[2] : $m[3]);

        return $path === '' ? null : $path;
    }

    /**
     * $path, declared by a file in the checkout's $rcDirectory, as a path relative to the checkout root; null when it
     * is absolute or climbs out of the checkout.
     */
    public static function insideCheckout(string $rcDirectory, string $path): ?string
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '~')) {
            return null;
        }
        $segments = [];
        foreach (explode('/', trim($rcDirectory, '/').'/'.$path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment !== '..') {
                $segments[] = $segment;
            } elseif (array_pop($segments) === null) {
                return null;
            }
        }

        return $segments === [] ? null : implode('/', $segments);
    }

    /**
     * Why the release the nearest Yarn config declares cannot run, $appRoot's before the checkout root's; null when
     * none is declared or it can. Both callables take a path relative to the checkout root.
     *
     * @param  callable(string): ?string  $read
     * @param  callable(string): bool  $exists
     */
    public static function unusable(callable $read, callable $exists, string $appRoot = ''): ?string
    {
        foreach (array_unique([trim($appRoot, '/'), '']) as $directory) {
            foreach (self::RC_FILES as $rcFile => $key) {
                $contents = $read(($directory === '' ? '' : $directory.'/').$rcFile);
                $declared = $contents === null ? null : self::declared($rcFile, $contents);
                if ($declared === null) {
                    continue;
                }
                $inside = self::insideCheckout($directory, $declared);

                return $inside !== null && $exists($inside) ? null : self::ignoredLine($rcFile, $key.' '.$declared, $inside === null);
            }
        }

        return null;
    }

    /** {@see unusable()} for a checkout read straight from disk, as detection reads it. */
    public static function unusableIn(string $projectDir): ?string
    {
        if (trim($projectDir) === '') {
            return null;
        }
        $context = ProjectContext::make($projectDir, []);

        return self::unusable($context->contents(...), $context->isFile(...));
    }

    /** The deploy log line for a release path not followed. */
    public static function ignoredLine(string $rcFile, string $path, bool $outside): string
    {
        return 'Running the build image\'s Yarn instead of the one '.$rcFile.' names ('.$path.'): '
            .($outside ? 'it is outside the checkout' : 'the checkout has no such file');
    }
}
