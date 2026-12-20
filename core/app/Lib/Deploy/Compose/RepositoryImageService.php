<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\Detect\DockerfileFinder;
use App\Lib\Deploy\Port\EnvVarDefault;
use App\Lib\Deploy\Port\PortMapping;
use App\Lib\Deploy\Sidecar\ComposeService;
use App\Lib\Deploy\Sidecar\ServiceRole;
use Symfony\Component\Yaml\Yaml;

/**
 * The service in a repository's own compose files that runs the image its Dockerfile builds: the one whose `build:`
 * names the Dockerfile, else the one whose `image:` is the image the repository publishes. Its port and the paths it
 * mounts say how that image is meant to run when the Dockerfile itself does not.
 */
final class RepositoryImageService
{
    public const MATCHED_BY_BUILD = 'build';

    public const MATCHED_BY_IMAGE = 'image';

    /** A file a laptop runs, read only when no other file names the image. */
    private const WORKSTATION_FILE_PATTERN = '/dev|debug|test|override/i';

    private const COMPOSE_FILE_PATTERN = '/^(?:docker-)?compose(?:[.\-_][^\/]*)?\.ya?ml$/i';

    /** Container paths that are the host's own devices and kernel views, never an app's state. */
    private const HOST_FACILITY_TARGETS = '#^/(?:dev|proc|sys)(?:/|$)#';

    /**
     * @param  array<string, mixed>  $service
     */
    private function __construct(
        public readonly string $file,
        public readonly string $name,
        public readonly string $matchedBy,
        private readonly array $service,
    ) {}

    /**
     * The files next to the Dockerfile before those at the root, `compose.yml` and `docker-compose.yml` before the rest
     * by name, and files named for a workstation after all of them: in each group a `build:` match before an `image:` one.
     *
     * @param  array<string, ?string>  $composeFiles  path relative to the repository root => contents (null when unreadable)
     */
    public static function find(string $dockerfile, array $composeFiles, ?string $projectIdentity): ?self
    {
        $dockerfile = self::normalise($dockerfile);
        foreach (self::groups($composeFiles, dirname($dockerfile)) as $group) {
            $found = self::buildingIn($group, $dockerfile) ?? self::runningImageIn($group, $projectIdentity);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** Whether a file name is one Compose reads, a variant such as `docker-compose.aio.yml` included. */
    public static function isComposeFileName(string $name): bool
    {
        return preg_match(self::COMPOSE_FILE_PATTERN, $name) === 1;
    }

    /** The container port of the service's first `ports:` entry. */
    public function containerPort(): ?int
    {
        foreach (is_array($this->service['ports'] ?? null) ? $this->service['ports'] : [] as $entry) {
            $mapping = PortMapping::isTcp($entry) ? PortMapping::parse($entry) : null;
            if ($mapping !== null) {
                return $mapping->containerPort ?? $mapping->hostPort;
            }
        }

        return null;
    }

    /**
     * The `entrypoint` and `command` the service runs the image with, each a non-empty string or list of strings, for
     * an image whose own CMD is no start command ({@see DockerfileFinder::cmdOnlyAsksForHelp()}): ecoron/SerpScrap's
     * docker/compose.yml runs `python -m serpscrap.api_server` from the image whose CMD is `--help`. Nothing from a file
     * named for a workstation (its command is a dev server), nor a value naming a variable the engine does not set.
     *
     * @return array{entrypoint?: string|list<string>, command?: string|list<string>}
     */
    public function startCommand(): array
    {
        if (self::isWorkstationFile($this->file)) {
            return [];
        }
        $start = [];
        foreach (['entrypoint', 'command'] as $key) {
            $value = self::startValue($this->service[$key] ?? null);
            if ($value === false) {
                return [];
            }
            if ($value !== null) {
                $start[$key] = $value;
            }
        }

        return $start;
    }

    /**
     * A start value as written, null when absent, false when it cannot be taken: empty, not strings, or naming `$`.
     *
     * @return string|list<string>|false|null
     */
    private static function startValue(mixed $value): string|array|false|null
    {
        if ($value === null) {
            return null;
        }
        $parts = is_string($value) ? [$value] : (is_array($value) && array_is_list($value) ? $value : null);
        if ($parts === null || $parts === []) {
            return false;
        }
        foreach ($parts as $part) {
            if (! is_string($part) || str_contains($part, '$')) {
                return false;
            }
        }
        if (is_string($value)) {
            return trim($value) === '' ? false : $value;
        }

        return $parts;
    }

    /**
     * Every container path the service mounts, named or bound; a bind of the checkout or its parent, of one file, or
     * of a host path onto the same path (`/etc/localtime`, the Docker socket) is the workstation's, not the app's state.
     *
     * @return list<string>
     */
    public function volumePaths(): array
    {
        $paths = [];
        foreach (is_array($this->service['volumes'] ?? null) ? $this->service['volumes'] : [] as $entry) {
            $path = $this->statePathOf($entry);
            if ($path !== null) {
                $paths[$path] = true;
            }
        }

        return array_keys($paths);
    }

    /**
     * @return array<string, mixed>
     */
    public static function servicesIn(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        try {
            $parsed = Yaml::parse($raw);
        } catch (\Throwable) {
            return [];
        }

        return is_array($parsed) && is_array($parsed['services'] ?? null) ? $parsed['services'] : [];
    }

    /**
     * The service whose `build:` resolves to $dockerfile, by name.
     *
     * @param  array<string, mixed>  $services
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public static function buildingService(array $services, string $composeDir, string $dockerfile): ?array
    {
        foreach ($services as $name => $service) {
            if (! is_array($service) || ! isset($service['build'])) {
                continue;
            }
            $build = $service['build'];
            $context = is_array($build) ? ($build['context'] ?? '.') : $build;
            $file = is_array($build) ? ($build['dockerfile'] ?? 'Dockerfile') : 'Dockerfile';
            if (! is_string($context) || ! is_string($file)) {
                continue;
            }
            if (self::normalise($composeDir.'/'.$context.'/'.$file) === self::normalise($dockerfile)) {
                return [(string) $name, $service];
            }
        }

        return null;
    }

    /** `./docker/../docker/Dockerfile` and `docker/Dockerfile` compare equal. */
    public static function normalise(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * @param  array<string, ?string>  $composeFiles
     * @return list<array<string, array<string, mixed>>> each group: path => its services
     */
    private static function groups(array $composeFiles, string $dockerfileDir): array
    {
        $dockerfileDir = self::normalise($dockerfileDir);
        $paths = array_keys($composeFiles);
        usort($paths, static fn (string $a, string $b): int => self::rank($a, $dockerfileDir) <=> self::rank($b, $dockerfileDir));

        $groups = [[], []];
        foreach ($paths as $path) {
            $services = self::servicesIn($composeFiles[$path]);
            if ($services !== []) {
                $groups[self::isWorkstationFile($path) ? 1 : 0][$path] = $services;
            }
        }

        return $groups;
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private static function rank(string $path, string $dockerfileDir): array
    {
        $dir = self::normalise(dirname($path));
        $name = basename($path);
        $primary = array_search(strtolower($name), ComposeFileInspector::COMPOSE_FILE_CANDIDATES, true);

        return [
            $dir === $dockerfileDir ? 0 : 1,
            $primary === false ? count(ComposeFileInspector::COMPOSE_FILE_CANDIDATES) : $primary,
            strtolower($name),
        ];
    }

    private static function isWorkstationFile(string $path): bool
    {
        return preg_match(self::WORKSTATION_FILE_PATTERN, basename($path)) === 1;
    }

    /**
     * @param  array<string, array<string, mixed>>  $group
     */
    private static function buildingIn(array $group, string $dockerfile): ?self
    {
        foreach ($group as $path => $services) {
            $found = self::buildingService($services, dirname($path), $dockerfile);
            if ($found !== null) {
                return new self($path, $found[0], self::MATCHED_BY_BUILD, $found[1]);
            }
        }

        return null;
    }

    /**
     * Of the services running the published image (Dispatcharr's `web` and `celery`), the first publishing a port.
     *
     * @param  array<string, array<string, mixed>>  $group
     */
    private static function runningImageIn(array $group, ?string $projectIdentity): ?self
    {
        foreach ($group as $path => $services) {
            $running = array_filter(
                $services,
                static fn (mixed $service): bool => is_array($service)
                    && ServiceRole::imageIsBuildOf(ComposeService::of($service)->image(), $projectIdentity)
            );
            if ($running === []) {
                continue;
            }
            $publishing = array_filter($running, static fn (array $service): bool => ! empty($service['ports']));
            $name = (string) array_key_first($publishing === [] ? $running : $publishing);

            return new self($path, $name, self::MATCHED_BY_IMAGE, $running[$name]);
        }

        return null;
    }

    private function statePathOf(mixed $entry): ?string
    {
        [$source, $target] = self::sourceAndTarget($entry);
        $target = rtrim(EnvVarDefault::resolve($target), '/');
        if (! str_starts_with($target, '/') || str_contains($target, '$') || preg_match(self::HOST_FACILITY_TARGETS, $target) === 1) {
            return null;
        }
        if ($source !== null && self::isPathSource($source) && ! $this->isStateBind($source, $target)) {
            return null;
        }

        return $target;
    }

    /**
     * Source (null for an anonymous volume) and container path of a short or long `volumes:` entry; a tmpfs has neither.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function sourceAndTarget(mixed $entry): array
    {
        if (is_string($entry)) {
            $fields = PortMapping::splitFields(trim($entry));

            return count($fields) === 1 ? [null, $fields[0]] : [EnvVarDefault::resolve(trim($fields[0])), trim($fields[1])];
        }
        if (! is_array($entry) || ! in_array(strtolower((string) ($entry['type'] ?? 'volume')), ['volume', 'bind'], true)) {
            return [null, ''];
        }
        $source = trim((string) ($entry['source'] ?? ''));

        return [$source === '' ? null : EnvVarDefault::resolve($source), trim((string) ($entry['target'] ?? ''))];
    }

    private static function isPathSource(string $source): bool
    {
        return preg_match('#^[./~]#', $source) === 1 || str_contains($source, '/');
    }

    private function isStateBind(string $source, string $target): bool
    {
        if (ComposeFileInspector::mountsSingleFile($source, $target)) {
            return false;
        }
        if (str_starts_with($source, '/')) {
            return rtrim($source, '/') !== $target;
        }

        return str_starts_with($source, '~') || ! self::isCheckoutOrAbove(dirname($this->file).'/'.$source);
    }

    /** `.`, `../` from `docker/`, `..` from the root: the checkout itself, or a directory holding it. */
    private static function isCheckoutOrAbove(string $path): bool
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..' && $parts !== [] && end($parts) !== '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return array_diff($parts, ['..']) === [];
    }
}
