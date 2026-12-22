<?php

namespace App\Lib\Deploy\Compose;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Which host paths a service's mounts, secrets and configs may bind: the checkout and the account's
 * ~/.panelalpha, never the Docker socket, checking every value an interpolated source can take.
 */
final class MountSourcePolicy
{
    /** @var list<string> */
    private const DOCKER_SOCKETS = ['/var/run/docker.sock', '/run/docker.sock'];

    /**
     * The socket itself, and the directories it sits in: `- /var/run:/var/run`
     * mounts the socket without naming it.
     */
    private const DOCKER_SOCKET_PATTERN = '#(^|:)\s*/(?:var/)?run(?:/docker\.sock)?(?:/)?(?::|$)#';

    /** @var list<string> */
    private const TYPES_BINDING_NOTHING = ['volume', 'tmpfs', 'image', 'cluster', 'npipe'];

    /** The account's own writable tree, trusted like `leavesProject()` documents. */
    private const PANELALPHA_DIR = '.panelalpha';

    /** The checkout directory under the home, which `--project-directory` points at: relative binds resolve against it. */
    private const CHECKOUT_DIR = 'project';

    /** `~` and $HOME are root's home, or the account's, which holds ~/docker. */
    private const HOME_REFERENCE = '#^(~|\$HOME\b|\$\{HOME\})#';

    /**
     * An override's `- !override /var/run/docker.sock:/s` is the same mount to compose.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    public static function isForbiddenMount(mixed $volume, array $env = [], ?string $accountUser = null, ?string $projectDir = null): bool
    {
        $volume = self::untagged($volume);
        if (is_string($volume)) {
            return self::isForbiddenShortMount($volume, $env, $accountUser, $projectDir);
        }

        return is_array($volume) && self::isForbiddenLongMount($volume, $env, $accountUser, $projectDir);
    }

    /**
     * Whether $source, which Compose reads as a path (a bind's source, an env file, a secret's `file:`), may lead
     * outside: every value it can take is checked, `data` as `./data`, and an unknowable one is refused, so
     * `${DATA_DIR:-./data}` passes and `${X:-/var/run}` does not.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    public static function isForbiddenPathIn(string $source, array $env, ?string $accountUser = null, ?string $projectDir = null): bool
    {
        $candidates = ComposeInterpolation::candidates($source, $env);

        return $candidates === null || self::isAnyForbiddenPath($candidates, $accountUser, $projectDir);
    }

    /** @param  list<string>  $paths  with no variable left in them */
    public static function isAnyForbiddenPath(array $paths, ?string $accountUser, ?string $projectDir): bool
    {
        foreach ($paths as $path) {
            $path = self::asPath($path);
            if (preg_match(self::DOCKER_SOCKET_PATTERN, $path) === 1 || self::isForbiddenSource($path, $accountUser, $projectDir)) {
                return true;
            }
        }

        return false;
    }

    /** A value Compose reads as a path, spelled so it is checked as one: `data` is `./data`. */
    public static function asPath(string $source): string
    {
        $source = trim($source);

        return $source === '' || preg_match('#^[./~]#', $source) === 1 ? $source : './'.$source;
    }

    /**
     * Compose interpolates the whole entry before splitting it ({@see ShortVolume}), so each value is
     * split the same way: `- /var/lib/mysql` is an anonymous volume, `- /{/../etc:/x}` binds /etc.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function isForbiddenShortMount(string $volume, array $env, ?string $accountUser, ?string $projectDir): bool
    {
        if (preg_match(self::DOCKER_SOCKET_PATTERN, $volume) === 1) {
            return true;
        }
        $entries = ComposeInterpolation::candidates(trim($volume), $env);
        if ($entries === null) {
            return true;
        }
        foreach ($entries as $entry) {
            if (self::isForbiddenShortEntry($entry, $accountUser, $projectDir)) {
                return true;
            }
        }

        return false;
    }

    /** Only the source side is a host path; a named volume has no leading slash and is not one of these. */
    private static function isForbiddenShortEntry(string $entry, ?string $accountUser, ?string $projectDir): bool
    {
        if (preg_match(self::DOCKER_SOCKET_PATTERN, $entry) === 1) {
            return true;
        }
        $source = ShortVolume::source($entry);

        return $source !== null
            && (ShortVolume::isWindowsPath($source) || self::isForbiddenSource($source, $accountUser, $projectDir));
    }

    /**
     * A bind source is a path even without a leading `./`, and the socket's directory counts here too:
     * `source: /var/run` hands over the daemon. A named volume's source is no path, but one with a slash or a leading
     * dot is no volume's name either, and a bind naming no source takes the one of the mount it is merged over.
     *
     * @param  array<mixed>  $volume
     * @param  array<string, list<?string>|string>  $env
     */
    private static function isForbiddenLongMount(array $volume, array $env, ?string $accountUser, ?string $projectDir): bool
    {
        $volume = array_map(self::untagged(...), $volume);
        $source = is_scalar($volume['source'] ?? null) ? (string) $volume['source'] : '';
        $target = is_scalar($volume['target'] ?? null) ? (string) $volume['target'] : '';
        if (in_array($target, self::DOCKER_SOCKETS, true)) {
            return true;
        }
        $type = $volume['type'] ?? null;
        $mayBeBind = self::mayBeBind($type, $env);
        if (trim($source) === '') {
            return $mayBeBind && $type !== null;
        }
        $candidates = ComposeInterpolation::candidates($source, $env);
        if ($candidates === null) {
            return true;
        }
        $paths = $mayBeBind ? $candidates : array_values(array_filter($candidates, static fn (string $name): bool => preg_match('#^\s*[.~]|/#', $name) === 1));

        return self::isAnyForbiddenPath($paths, $accountUser, $projectDir);
    }

    /**
     * A mount's `type:` as Compose will read it: anything but the types that bind nothing, a missing one included.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function mayBeBind(mixed $type, array $env): bool
    {
        $types = is_string($type) ? ComposeInterpolation::candidates($type, $env) : null;

        return $types === null || array_diff($types, self::TYPES_BINDING_NOTHING) !== [];
    }

    /**
     * Absolute sources only in the checkout or ~/.panelalpha: the rest is the account container's (/home:
     * inner daemon data-root, /run: init state, /usr: binaries init runs as root); a denylist would miss /tmp.
     */
    private static function isForbiddenSource(string $source, ?string $accountUser = null, ?string $projectDir = null): bool
    {
        $source = trim($source);
        if (self::escapesThroughSymlink($source, $projectDir)) {
            return true;
        }
        if (preg_match(self::HOME_REFERENCE, $source) === 1) {
            return true;
        }
        if (str_starts_with($source, '.')) {
            return self::leavesProject($source);
        }
        if (! str_starts_with($source, '/')) {
            return false;
        }

        return self::isForbiddenAbsoluteSource(self::normalisedAbsolute($source), $accountUser, $projectDir);
    }

    /**
     * Docker follows symlinks in a bind source, and a checkout keeps them. The account owns ~/.panelalpha too and
     * can link from it to the socket, so it is walked as well ({@see LinkedSource} asks root where core cannot look).
     */
    private static function escapesThroughSymlink(string $source, ?string $projectDir): bool
    {
        return $projectDir !== null && str_starts_with($projectDir, '/') && preg_match('#^[./]#', $source) === 1
            && LinkedSource::escapes($source, $projectDir);
    }

    /**
     * $source is normalised (`/home/u/.panelalpha/../docker` is /home/u/docker). The root is refused,
     * ~/.panelalpha, the one writable tree a rebuild keeps, allowed, anything else only in the checkout.
     */
    private static function isForbiddenAbsoluteSource(string $source, ?string $accountUser, ?string $projectDir): bool
    {
        if ($source === '/') {
            return true;
        }
        if (self::isOwnPanelalpha($source, $accountUser, $projectDir)) {
            return false;
        }
        if ($projectDir === null || ! str_starts_with($projectDir, '/')) {
            return true;
        }
        $checkout = basename(rtrim($projectDir, '/'));

        return ! self::isUnderAny($source, array_map(static fn (string $home): string => $home.'/'.$checkout, AccountHome::pathsFor($projectDir)));
    }

    /** Whether normalised absolute $source is the account's ~/.panelalpha, or the one staged beside $projectDir, or under it. */
    private static function isOwnPanelalpha(string $source, ?string $accountUser, ?string $projectDir): bool
    {
        if ($accountUser === null || preg_match('/^[a-z_][a-z0-9_.-]*$/i', $accountUser) !== 1) {
            return false;
        }
        $live = "/home/{$accountUser}";
        $homes = $projectDir === null ? [] : AccountHome::pathsFor($projectDir);
        $own = array_filter($homes, static fn (string $home): bool => str_starts_with($home.'/', $live.'/'));

        return self::isUnderAny($source, array_map(static fn (string $home): string => $home.'/'.self::PANELALPHA_DIR, [$live, ...$own]));
    }

    /** @param  list<string>  $directories */
    private static function isUnderAny(string $source, array $directories): bool
    {
        foreach ($directories as $directory) {
            if ($source === $directory || str_starts_with($source, $directory.'/')) {
                return true;
            }
        }

        return false;
    }

    private static function untagged(mixed $value): mixed
    {
        return $value instanceof TaggedValue ? $value->getValue() : $value;
    }

    private static function normalisedAbsolute(string $source): string
    {
        $segments = [];
        foreach (explode('/', $source) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }

    /**
     * A relative bind resolves against ~/project. Only the checkout and ~/.panelalpha and paths under them are allowed,
     * so no bind reaches the home itself, its docker/ data-root or anything past ~.
     */
    private static function leavesProject(string $source): bool
    {
        $first = self::relativeFirstSegment($source);

        return $first !== self::CHECKOUT_DIR && $first !== self::PANELALPHA_DIR;
    }

    /**
     * The first path component once `.`/`..` are resolved against `~/project`: a name, null for the home
     * itself (`../`), or false for more `..` than there were parts to pop (past `~`).
     */
    private static function relativeFirstSegment(string $source): string|false|null
    {
        $segments = [self::CHECKOUT_DIR];
        foreach (explode('/', $source) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return false;
                }
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return $segments[0] ?? null;
    }
}
