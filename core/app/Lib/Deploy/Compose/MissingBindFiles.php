<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\Port\PortMapping;

/**
 * Files a compose service binds from the checkout that the repository leaves out and ships an example of beside it
 * (`config.yaml` with `config.example.yaml`). Docker would create a directory in the missing file's place, and the
 * mount over the image's file then fails with "not a directory". A file bind with no such example is refused before
 * `up` instead ({@see of()}), so the deploy names the file to add rather than the mount dockerd refused.
 */
final class MissingBindFiles
{
    private const FILE_NAME = '/\.(?:json|env|conf|cfg|ya?ml|toml|ini|xml|php|js|py|properties)$|^caddyfile$/i';

    /** Hidden names that are files by convention, whatever the other side of the bind is called. */
    private const DOTFILES = ['.env', '.htpasswd', '.htaccess', '.npmrc', '.yarnrc', '.pgpass', '.netrc', '.gitconfig'];

    /** How a repository names the example of `<stem>.<ext>`, `%s` the stem and `%e` the extension. */
    private const EXAMPLE_NAMES = [
        '%s.%e.example', '%s.%e.sample', '%s.%e.dist', '%s.%e.template', '%s.%e.default',
        '%s.example.%e', '%s.sample.%e', '%s.dist.%e', '%s.template.%e', '%s.default.%e',
        '%s-example.%e', '%s_example.%e', '%s-sample.%e', 'example.%s.%e',
    ];

    /**
     * @param  array<string, mixed>  $compose  the run file, whose relative paths are relative to $projectDir
     * @param  callable(string): bool  $exists  whether a path exists in the checkout
     * @param  array<string, list<?string>|string>  $env  what each variable may be set to ({@see ComposeInterpolation})
     * @return array<string, string> missing absolute path => the absolute path of its example
     */
    public static function examples(array $compose, string $projectDir, callable $exists, array $env = []): array
    {
        $projectDir = rtrim($projectDir, '/');
        $services = $compose['services'] ?? null;
        if (! is_array($services) || $projectDir === '') {
            return [];
        }

        $found = [];
        foreach ($services as $service) {
            foreach (is_array($service) && is_array($service['volumes'] ?? null) ? $service['volumes'] : [] as $volume) {
                $path = self::fileSource($volume, $projectDir, $env);
                if ($path === null || isset($found[$path]) || $exists($path)) {
                    continue;
                }
                $example = self::exampleOf($path, $exists);
                if ($example !== null) {
                    $found[$path] = $example;
                }
            }
        }

        return $found;
    }

    /**
     * @param  callable(string): bool  $exists
     */
    private static function exampleOf(string $path, callable $exists): ?string
    {
        $dir = dirname($path);
        $base = basename($path);
        $dot = strrpos($base, '.');
        if ($dot === false || $dot === 0) {
            foreach (['.example', '.sample', '.dist', '.template', '.default'] as $suffix) {
                if ($exists($dir.'/'.$base.$suffix)) {
                    return $dir.'/'.$base.$suffix;
                }
            }

            return null;
        }
        $stem = substr($base, 0, $dot);
        $extension = substr($base, $dot + 1);
        foreach (self::EXAMPLE_NAMES as $pattern) {
            $candidate = $dir.'/'.str_replace(['%s', '%e'], [$stem, $extension], $pattern);
            if ($exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The bind's source, absolute and strictly inside the checkout, when it reads as a file: a named volume, a
     * directory or a path outside the checkout is not one.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    private static function fileSource(mixed $volume, string $projectDir, array $env): ?string
    {
        $source = self::bindSource($volume);
        if ($source === null) {
            return null;
        }
        $candidates = ComposeInterpolation::candidates($source, $env);
        if ($candidates === null || count($candidates) !== 1) {
            return null;
        }
        $source = trim($candidates[0]);
        if (! str_starts_with($source, './') && ! str_starts_with($source, '/')) {
            return null;
        }
        $path = self::normalised(str_starts_with($source, '/') ? $source : $projectDir.'/'.$source);

        return $path !== null && str_starts_with($path, $projectDir.'/') && preg_match(self::FILE_NAME, basename($path)) === 1
            ? $path
            : null;
    }

    /** `.` and `..` resolved without touching the disk; null when `..` climbs past the root. */
    private static function normalised(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return '/'.implode('/', $parts);
    }

    private static function bindSource(mixed $volume): ?string
    {
        if (is_string($volume)) {
            $parts = PortMapping::splitFields(trim($volume));

            return count($parts) >= 2 ? $parts[0] : null;
        }

        return is_array($volume) && strtolower((string) ($volume['type'] ?? '')) === 'bind' && is_string($volume['source'] ?? null)
            ? $volume['source']
            : null;
    }

    /**
     * @param  array<string, mixed>  $compose  the run file, whose relative paths are relative to $projectDir
     * @param  (\Closure(string): bool)|null  $exists  whether anything (a file or a directory) is at a host path, for tests
     * @return list<array{source: string, target: string}> one per missing file bind, sorted by source
     */
    public static function of(array $compose, string $projectDir, ?\Closure $exists = null): array
    {
        $projectDir = rtrim($projectDir, '/');
        $services = $compose['services'] ?? null;
        if ($projectDir === '' || ! is_array($services)) {
            return [];
        }
        $exists ??= static fn (string $path): bool => file_exists($path);
        $missing = [];
        foreach ($services as $service) {
            if (! is_array($service) || self::startsOnlyWhenAsked($service)) {
                continue;
            }
            foreach (is_array($service['volumes'] ?? null) ? $service['volumes'] : [] as $volume) {
                $bind = self::fileBind($volume);
                if ($bind === null) {
                    continue;
                }
                [$source, $target] = $bind;
                $missing[$source] ??= $target;
            }
        }
        $found = [];
        foreach ($missing as $source => $target) {
            if (! $exists($projectDir.'/'.$source)) {
                $found[] = ['source' => (string) $source, 'target' => $target];
            }
        }
        usort($found, static fn (array $a, array $b): int => strcmp($a['source'], $b['source']));

        return $found;
    }

    /**
     * The sentence a deploy reports: the path the compose file names, the one Docker would mount there, and
     * what to add. The engine words it, so {@see DeployFailureExplainer} recognises
     * its own sentence and reports it as a rule, not as an unexplained failure.
     */
    public static function sentence(string $source, string $target = ''): string
    {
        if ($target === '' || $target === $source) {
            return "The compose file binds `{$source}`, and the project has no `{$source}`: Docker creates a "
                .'directory in its place, which cannot be mounted over a file. Add `'.$source.'` to the project '
                .'— often by copying the example the repository ships — then deploy again.';
        }

        return "The compose file binds `{$source}` onto `{$target}`, and the project has no `{$source}`: Docker "
            .'creates a directory in its place, which cannot be mounted over a file. Add `'.$source.'` to the '
            .'project — often by copying the example the repository ships — then deploy again.';
    }

    /**
     * The source and target of a volume that reads as a bind of one file in the checkout, else null: a named
     * volume, an anonymous one, a host path outside the checkout (absolute, `~`, `$HOME`, an unexpanded
     * variable), a path that climbs out, one the engine writes itself, and a directory bind all stay out.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function fileBind(mixed $volume): ?array
    {
        [$source, $target] = ComposeFileInspector::readBindVolume($volume);
        $source = $source === null ? '' : trim(str_replace('\\', '/', $source));
        $target = trim(str_replace('\\', '/', (string) $target));
        if ($source === '' || $target === '' || str_ends_with($target, '/')) {
            return null;
        }
        // A bare name is a named volume; only `.`,`/`,`~`, `$` or a separator makes it a host path.
        if (! preg_match('#^[.~$/]|\/#', $source)) {
            return null;
        }
        if (str_starts_with($source, '/') || str_starts_with($source, '~') || preg_match('#^\$(?:\{HOME\}|HOME\b)#', $source)) {
            return null;
        }
        if (str_contains($source, '$')) {
            return null;
        }
        $relative = preg_replace('#^\./#', '', $source);
        $relative = is_string($relative) ? $relative : '';
        if ($relative === '' || in_array('..', explode('/', $relative), true)) {
            return null;
        }
        if (self::isEngineArtifact($relative)) {
            return null;
        }
        if (! ComposeFileInspector::mountsSingleFile(self::asFileName($source), self::asFileName($target))) {
            return null;
        }

        return [$relative, $target];
    }

    /**
     * The path as far as its name says it is a file, else an empty string: a `.d` name ({@see unlessDirectoryName()})
     * and a bare hidden name ({@see unlessHiddenName()}) say nothing.
     */
    private static function asFileName(string $path): string
    {
        return self::unlessHiddenName(self::unlessDirectoryName($path));
    }

    /**
     * `.db`, `.data`, `.ssh`, `.next`, `.cache`: a name that is only a dot and a word is a hidden name, not a stem
     * with an extension, and is as often a directory (`./packages/web/.db:/var/lib/postgresql/data`,
     * github.com/mikearnaldi/accountability) as a file, so it says nothing about a file on that side of the bind
     * (empty string). The well-known dotfiles stay files, and `.env.local` or `.my.cnf` keep their extension.
     */
    private static function unlessHiddenName(string $path): string
    {
        $base = basename(rtrim($path, '/'));
        if (preg_match('/^\.[^.]+$/', $base) !== 1 || in_array(strtolower($base), self::DOTFILES, true)) {
            return $path;
        }

        return '';
    }

    /**
     * `conf.d`, `docker-entrypoint-initdb.d`: a `.d` name is a directory by convention, not a file extension, so
     * it says nothing about a file on that side of the bind (empty string), and Compose creating it is the deploy
     * working.
     */
    private static function unlessDirectoryName(string $path): string
    {
        return preg_match('#\.d/*$#i', $path) === 1 ? '' : $path;
    }

    /**
     * A service with `profiles:` starts only when the deploy asks for it, and a deploy that never starts it
     * never mounts what it binds.
     *
     * @param  array<string, mixed>  $service
     */
    private static function startsOnlyWhenAsked(array $service): bool
    {
        return is_array($service['profiles'] ?? null) && $service['profiles'] !== [];
    }

    /** A file the engine writes into the checkout itself: not the project's to add. */
    private static function isEngineArtifact(string $relative): bool
    {
        $first = explode('/', $relative)[0];

        return str_starts_with($first, '.panelalpha')
            || in_array($first, EngineArtifacts::reservedNames(), true);
    }
}
