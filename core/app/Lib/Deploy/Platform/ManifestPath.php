<?php

namespace App\Lib\Deploy\Platform;

/**
 * A path a manifest names, taken inside a base directory and nowhere else. A manifest is tenant input, while core and
 * the root broker can read and write every account's home: the value is only ever a relative path, with every `.`,
 * `..` and empty segment dropped, and every link on it is followed to check that it still ends inside the base.
 */
final class ManifestPath
{
    /**
     * $value joined to $base, or null when a link on it leads out of $base. A part that does not exist yet, such as a
     * build's output directory, is checked through its deepest existing parent.
     */
    public static function resolve(string $base, string $value): ?string
    {
        if (str_contains($value, "\0")) {
            return null;
        }
        $base = rtrim($base, '/');
        $segments = self::segments($value);
        if (! self::staysInside($base === '' ? '/' : $base, $segments)) {
            return null;
        }

        return $segments === [] ? $base : $base.'/'.implode('/', $segments);
    }

    /** $value as the relative path {@see resolve()} joins, '' for the base itself, or null when it leads out. */
    public static function relative(string $base, string $value): ?string
    {
        return self::resolve($base, $value) === null ? null : implode('/', self::segments($value));
    }

    /** @return list<string> */
    private static function segments(string $value): array
    {
        return array_values(array_filter(
            explode('/', $value),
            static fn (string $segment): bool => ! in_array($segment, ['', '.', '..'], true)
        ));
    }

    /**
     * Each segment resolved in turn, so a link anywhere on the path is followed before the next one is read.
     *
     * @param  list<string>  $segments
     */
    private static function staysInside(string $base, array $segments): bool
    {
        clearstatcache(true);
        if (! self::exists($base)) {
            return self::isProvablyMissing($base);
        }
        $root = realpath($base);
        if ($root === false) {
            return false;
        }

        $current = $root;
        foreach ($segments as $segment) {
            $next = rtrim($current, '/').'/'.$segment;
            if (! self::exists($next)) {
                return self::isSearchableDirectory($current);
            }
            $current = realpath($next);
            if ($current === false || ! self::isWithin($current, $root)) {
                return false;
            }
        }

        return true;
    }

    /** A dangling link exists too: it is refused when followed, never taken for a path still to be created. */
    private static function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    /** Missing for certain: its nearest existing parent is a directory that can be searched, so nothing is hidden. */
    private static function isProvablyMissing(string $path): bool
    {
        $parent = dirname($path);
        if ($parent === $path) {
            return false;
        }

        return self::exists($parent) ? self::isSearchableDirectory($parent) : self::isProvablyMissing($parent);
    }

    private static function isSearchableDirectory(string $dir): bool
    {
        return is_dir($dir) && is_executable($dir);
    }

    private static function isWithin(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/').'/');
    }
}
