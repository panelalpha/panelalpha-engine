<?php

namespace App\Lib\Deploy\Compose;

use App\System;
use App\System\Privileged;

/**
 * Where a bind source in the account's home really leads, since dockerd follows a committed symlink
 * (`data -> /var/run`). Core sees the home at the account's path; a target outside it is never followed.
 */
final class LinkedSource
{
    /** The kernel's own limit on links followed in one lookup. */
    private const MAX_LINKS = 40;

    private const PANELALPHA_DIR = '.panelalpha';

    /** Entries of the home the account may keep closed to core and the engine binds: root looks in them instead. */
    private const SEARCHED_AS_ROOT = [self::PANELALPHA_DIR, '.cache'];

    /** Whether a path in the account's ~/.panelalpha or ~/.cache, which core may not search, is a link (null: root could not tell). */
    private static ?\Closure $isLinkAsRoot = null;

    /**
     * Whether $source (relative to $projectDir, or absolute as the account sees it) leaves the home, goes
     * through a link ending outside ~/project and ~/.panelalpha, or cannot be inspected. No link: the text checks own it.
     */
    public static function escapes(string $source, string $projectDir): bool
    {
        return self::endsOutside($source, $projectDir, [self::PANELALPHA_DIR]);
    }

    /**
     * Whether $path, relative to $projectDir, goes through a link ending outside ~/project, or cannot be inspected:
     * core reads an included or extended compose file itself, so a link to the rest of the home must not reach it.
     */
    public static function leavesCheckout(string $path, string $projectDir): bool
    {
        return self::endsOutside($path, $projectDir, []);
    }

    /**
     * $read, refusing a path {@see leavesCheckout()}.
     *
     * @param  callable(string): ?string  $read  project-relative path => contents
     * @return \Closure(string): ?string
     */
    public static function readingInsideCheckout(callable $read, string $projectDir): \Closure
    {
        return static function (string $path) use ($read, $projectDir): ?string {
            if (self::leavesCheckout($path, $projectDir)) {
                throw new \InvalidArgumentException("The compose file reads {$path}, a link that leads outside the project.");
            }

            return $read($path);
        };
    }

    /** Test seam for the root check of a link (true, false, or null when root could not tell), null restores it. */
    public static function checkLinksAsRootWith(?\Closure $isLink): void
    {
        self::$isLinkAsRoot = $isLink;
    }

    /** @param  list<string>  $alsoAllowed  home entries besides the checkout a link may end in */
    private static function endsOutside(string $source, string $projectDir, array $alsoAllowed): bool
    {
        $projectDir = rtrim($projectDir, '/');
        $home = dirname($projectDir);
        $project = basename($projectDir);
        $accountHomes = AccountHome::pathsFor($projectDir);
        if (! is_dir($home)) {
            return false;
        }

        $start = self::walkStart(trim($source), $project, $accountHomes);
        if (is_bool($start)) {
            return $start;
        }

        clearstatcache();
        $walk = self::walk(['segments' => $start[0], 'pending' => $start[1], 'missing' => 0, 'followed' => 0], $home, $accountHomes);
        if ($walk === null) {
            return true;
        }

        if ($walk['followed'] === 0) {
            return false;
        }

        return ! in_array($walk['segments'][0] ?? null, [$project, ...$alsoAllowed], true);
    }

    /**
     * Outside the home only an absolute source's text can be judged, but a `..` in it may climb back in.
     *
     * @param  list<string>  $accountHomes
     * @return bool|array{0: list<string>, 1: list<string>} the verdict, or the walk's segments and pending parts
     */
    private static function walkStart(string $source, string $project, array $accountHomes): bool|array
    {
        if (str_starts_with($source, '/')) {
            $pending = self::inHome($source, $accountHomes);
            if ($pending === null) {
                return in_array('..', explode('/', $source), true);
            }

            return [[], $pending];
        }

        return [[$project], explode('/', $source)];
    }

    /**
     * `missing` counts the trailing segments that do not exist (yet); null once the walk escapes.
     *
     * @param  array{segments: list<string>, pending: list<string>, missing: int, followed: int}  $walk
     * @param  list<string>  $accountHomes
     * @return array{segments: list<string>, pending: list<string>, missing: int, followed: int}|null
     */
    private static function walk(array $walk, string $home, array $accountHomes): ?array
    {
        while ($walk['pending'] !== []) {
            $name = array_shift($walk['pending']);
            if ($name === '' || $name === '.') {
                continue;
            }
            $walk = $name === '..' ? self::stepBack($walk) : self::stepInto($walk, $name, $home, $accountHomes);
            if ($walk === null) {
                return null;
            }
        }

        return $walk;
    }

    /**
     * Back out of what compose would create, and onto the real tree.
     *
     * @param  array{segments: list<string>, pending: list<string>, missing: int, followed: int}  $walk
     * @return array{segments: list<string>, pending: list<string>, missing: int, followed: int}|null
     */
    private static function stepBack(array $walk): ?array
    {
        if ($walk['segments'] === []) {
            return null;
        }
        array_pop($walk['segments']);
        $walk['missing'] = max(0, $walk['missing'] - 1);

        return $walk;
    }

    /**
     * An absent part is fine, as compose creates it; a directory we may not search could hide a link.
     *
     * @param  array{segments: list<string>, pending: list<string>, missing: int, followed: int}  $walk
     * @param  list<string>  $accountHomes
     * @return array{segments: list<string>, pending: list<string>, missing: int, followed: int}|null
     */
    private static function stepInto(array $walk, string $name, string $home, array $accountHomes): ?array
    {
        $parent = self::join($home, $walk['segments']);
        $walk['segments'][] = $name;
        if ($walk['missing'] > 0) {
            $walk['missing']++;

            return $walk;
        }
        $path = $parent.'/'.$name;
        if (! is_link($path)) {
            if (@lstat($path) === false) {
                if (! is_executable($parent)) {
                    return self::whereCoreCannotSearch($walk, $path);
                }
                $walk['missing'] = 1;
            }

            return $walk;
        }

        array_pop($walk['segments']);

        return self::throughLink($walk, $path, $accountHomes);
    }

    /**
     * ~/.panelalpha is the account's 0700, and ~/.cache may be, so core cannot see a link the account made in it: root
     * says whether $path is one, and a link or no answer is refused (the engine makes none there). Anywhere else, an
     * unsearchable directory is.
     *
     * @param  array{segments: list<string>, pending: list<string>, missing: int, followed: int}  $walk
     * @return array{segments: list<string>, pending: list<string>, missing: int, followed: int}|null
     */
    private static function whereCoreCannotSearch(array $walk, string $path): ?array
    {
        if (! in_array($walk['segments'][0] ?? null, self::SEARCHED_AS_ROOT, true)) {
            return null;
        }
        $isLink = self::$isLinkAsRoot ?? self::isLinkAsRoot(...);

        return $isLink($path) === false ? $walk : null;
    }

    /** `test -L` as root: exit 0 is a link, 1 is not, anything else (refused, broker down) is no answer. */
    private static function isLinkAsRoot(string $path): ?bool
    {
        return match ((new System)->runProcess(Privileged::files()->isSymlink($path))->getExitCode()) {
            0 => true,
            1 => false,
            default => null,
        };
    }

    /**
     * @param  array{segments: list<string>, pending: list<string>, missing: int, followed: int}  $walk
     * @param  list<string>  $accountHomes
     * @return array{segments: list<string>, pending: list<string>, missing: int, followed: int}|null
     */
    private static function throughLink(array $walk, string $path, array $accountHomes): ?array
    {
        $target = @readlink($path);
        if ($target === false || ++$walk['followed'] > self::MAX_LINKS) {
            return null;
        }
        if (str_starts_with($target, '/')) {
            $next = self::inHome($target, $accountHomes);
            if ($next === null) {
                return null;
            }
            $walk['segments'] = [];
        } else {
            $next = explode('/', $target);
        }
        $walk['pending'] = [...$next, ...$walk['pending']];

        return $walk;
    }

    /**
     * The parts of absolute $path below the first of $homes it starts in, `..` kept for the walk, or null when it
     * starts in none. Not normalised first: `link/..` is the parent of the link's target.
     *
     * @param  list<string>  $homes
     * @return list<string>|null
     */
    private static function inHome(string $path, array $homes): ?array
    {
        $parts = array_values(array_filter(
            explode('/', $path),
            static fn (string $part): bool => $part !== '' && $part !== '.'
        ));
        foreach ($homes as $home) {
            $prefix = explode('/', trim($home, '/'));
            if (array_slice($parts, 0, count($prefix)) === $prefix) {
                return array_slice($parts, count($prefix));
            }
        }

        return null;
    }

    /** @param list<string> $segments */
    private static function join(string $home, array $segments): string
    {
        return $segments === [] ? $home : $home.'/'.implode('/', $segments);
    }
}
