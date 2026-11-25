<?php

namespace App\Lib\Deploy\Platform;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the manifests in `resources/platforms/` and `resources/apps/<id>/panelalpha.yaml`, highest `priority`
 * first, ties by id; a malformed file throws on load.
 */
final class PlatformRegistry
{
    /** What an app's manifest is called inside its own directory. */
    public const APP_FILENAME = 'panelalpha.yaml';

    /**
     * Recipe ids that name another recipe, the one that builds alike and decides after the build how it is served
     * ({@see ServePlan}), as a request, an app config's `extends` or a project's stored choice may name them.
     */
    private const MERGED = [
        'nextjs-export' => 'nextjs',
        'sveltekit-static' => 'sveltekit',
        'astro-ssr' => 'astro',
    ];

    /** @var array<string, list<PlatformManifest>> */
    private static array $cache = [];

    /**
     * Where the shipped manifests live: `core/resources/platforms/`, `realpath()`d when it exists so the cache key
     * and a "not found" message are a path someone can paste.
     */
    public static function defaultDirectory(): string
    {
        return self::resolve('platforms');
    }

    /** Where the shipped apps live: `core/resources/apps/`. */
    public static function defaultAppDirectory(): string
    {
        return self::resolve('apps');
    }

    /**
     * Every root a shipped manifest can come from.
     *
     * @return list<string>
     */
    public static function defaultDirectories(): array
    {
        return [self::defaultDirectory(), self::defaultAppDirectory()];
    }

    private static function resolve(string $name): string
    {
        $path = __DIR__.'/../../../../resources/'.$name;

        return realpath($path) ?: $path;
    }

    /**
     * Every manifest, highest priority first; only the first (platforms) root must exist, as an engine with no
     * apps still deploys.
     *
     * @return list<PlatformManifest>
     *
     * @throws ManifestException
     */
    public static function all(?string $directory = null): array
    {
        $directories = $directory === null
            ? self::defaultDirectories()
            : [rtrim($directory, '/')];
        $key = implode(':', $directories);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        if (! is_dir($directories[0])) {
            throw new ManifestException("Platform manifest directory not found: {$directories[0]}");
        }

        return self::$cache[$key] = self::byPriority(self::loadAll($directories));
    }

    /**
     * @param  list<string>  $directories
     * @return list<PlatformManifest>
     *
     * @throws ManifestException
     */
    private static function loadAll(array $directories): array
    {
        $manifests = [];
        $seen = [];
        foreach (self::manifestFiles($directories) as $path) {
            $manifest = self::load($path);
            if (isset($seen[$manifest->id])) {
                throw new ManifestException(
                    "Duplicate platform id '{$manifest->id}' in {$path} and {$seen[$manifest->id]}"
                );
            }
            $seen[$manifest->id] = $path;
            $manifests[] = $manifest;
        }

        return $manifests;
    }

    /**
     * @param  list<PlatformManifest>  $manifests
     * @return list<PlatformManifest>
     */
    private static function byPriority(array $manifests): array
    {
        usort(
            $manifests,
            static fn (PlatformManifest $a, PlatformManifest $b): int => $b->priority <=> $a->priority
                ?: strcmp($a->id, $b->id)
        );

        return $manifests;
    }

    /**
     * @throws ManifestException
     */
    public static function load(string $path): PlatformManifest
    {
        $raw = @file_get_contents($path);
        if (! is_string($raw) || trim($raw) === '') {
            throw new ManifestException("Unreadable or empty platform manifest: {$path}");
        }

        try {
            $decoded = Yaml::parse($raw);
        } catch (ParseException $e) {
            throw new ManifestException(
                "Invalid YAML in platform manifest {$path}: ".$e->getMessage(),
                0,
                $e
            );
        }

        if (! is_array($decoded)) {
            throw new ManifestException("Platform manifest {$path} does not contain a mapping");
        }

        return PlatformManifest::fromArray($decoded, self::sourceName($path));
    }

    /**
     * How a manifest names itself in an error message: its path below `resources/` (thirty are `panelalpha.yaml`),
     * else, for a fixture or an operator's directory, its last two path segments.
     */
    private static function sourceName(string $path): string
    {
        $normalised = str_replace('\\', '/', $path);
        $marker = '/resources/';
        $at = strrpos($normalised, $marker);
        if ($at !== false) {
            return substr($normalised, $at + strlen($marker));
        }

        $parts = explode('/', $normalised);

        return implode('/', array_slice($parts, -2));
    }

    /**
     * The manifest producing a strategy id: `$runtime` picks among those sharing one (astro static vs Node),
     * else the highest-priority match wins.
     */
    public static function findByStrategy(
        string $strategy,
        ?string $runtime = null,
        ?string $directory = null
    ): ?PlatformManifest {
        $fallback = null;
        foreach (self::all($directory) as $manifest) {
            if ($manifest->strategy !== $strategy) {
                continue;
            }
            if ($runtime !== null && $manifest->runtime === $runtime) {
                return $manifest;
            }
            $fallback ??= $manifest;
        }

        return $fallback;
    }

    /**
     * The manifest with this id; the source recipes are consulted last, and only without `$directory`, as their
     * ids reach persisted decisions.
     */
    public static function find(string $id, ?string $directory = null): ?PlatformManifest
    {
        $id = self::canonicalId($id);
        foreach (self::all($directory) as $manifest) {
            if ($manifest->id === $id) {
                return $manifest;
            }
        }

        return $directory === null ? SourceRecipes::findById($id) : null;
    }

    /** The recipe $id names: itself, or the one it is part of. */
    public static function canonicalId(string $id): string
    {
        return self::MERGED[$id] ?? $id;
    }

    /**
     * The manifest a persisted detect decision came from, or null: Railpack and the fallbacks name none.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function forDecision(array $decision, ?string $directory = null): ?PlatformManifest
    {
        $id = $decision['platform'] ?? null;

        return is_string($id) && $id !== '' ? self::find($id, $directory) : null;
    }

    /**
     * forDecision(), else the manifest the project's own app config describes when detection chose it: a
     * repository's `.panelalpha/panelalpha.yaml` with its own `id:` is registered nowhere.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function forDecisionOrAppConfig(array $decision, ?AppConfig $appConfig): ?PlatformManifest
    {
        $manifest = self::forDecision($decision);
        if ($manifest !== null || $appConfig === null) {
            return $manifest;
        }
        try {
            $own = SourceRecipes::fromAppConfig($appConfig, 'project');
        } catch (ManifestException) {
            return null;
        }

        return $own !== null && $own->id === ($decision['platform'] ?? null) ? $own : null;
    }

    /** Drop the cache. Tests that write manifests to a temp dir need this. */
    public static function flush(): void
    {
        self::$cache = [];
        SourceRecipes::flush();
    }

    /**
     * The YAML files directly in each root and `<subdir>/panelalpha.yaml` one level down; `_`- and `.`-prefixed
     * entries are supporting material (the JSON Schema, shared fragments), not platforms.
     *
     * @param  list<string>  $directories
     * @return list<string>
     */
    private static function manifestFiles(array $directories): array
    {
        $files = [];
        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }
            foreach (scandir($directory) ?: [] as $entry) {
                if (str_starts_with($entry, '_') || str_starts_with($entry, '.')) {
                    continue;
                }
                $path = $directory.'/'.$entry;
                if (is_file($path) && self::isManifestName($entry)) {
                    $files[] = $path;

                    continue;
                }
                $nested = $path.'/'.self::APP_FILENAME;
                if (is_dir($path) && is_file($nested)) {
                    $files[] = $nested;
                }
            }
        }
        sort($files);

        return $files;
    }

    private static function isManifestName(string $entry): bool
    {
        $lower = strtolower($entry);

        return str_ends_with($lower, '.yaml') || str_ends_with($lower, '.yml');
    }
}
