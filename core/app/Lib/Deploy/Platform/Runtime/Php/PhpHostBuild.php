<?php

namespace App\Lib\Deploy\Platform\Runtime\Php;

use App\Lib\Deploy\CacheManager\PhpBaseImage;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Platform\Runtime\HostBuildCommands;
use App\Lib\Deploy\ProjectCache;
use App\System\Privileged\PhpBuildSteps;

/**
 * A PHP project's build on the host: `composer install` in a throwaway container from the shared base the app is
 * served from, so the PHP minor and extensions are real, writing `vendor/` into the bind-mounted `~/project`. The
 * root broker owns the script; this decides its values.
 */
final class PhpHostBuild
{
    /**
     * The plugins the host install lets Composer run, by package name: they write files a project loads
     * (symfony/runtime's `autoload_runtime.php`); a plugin running a build belongs to the manifest's steps.
     *
     * @var list<string>
     */
    public const INSTALLER_PLUGINS = [
        'composer/installers',
        'drupal/core-composer-scaffold',
        'drupal/core-recipe-unpack',
        'drupal/core-project-message',
        'symfony/runtime',
    ];

    /** Merges the composer.json files a modular app names under `extra.merge-plugin` into its own. */
    public const MERGE_PLUGIN = 'wikimedia/composer-merge-plugin';

    /**
     * Each installer allowed, then a last `"*": false`: an unmentioned plugin throws PluginBlockedException
     * under --no-interaction. It replaces the project's own list, so `"*": true` there re-enables nothing.
     *
     * @return array<string, bool>
     */
    public static function allowPlugins(): array
    {
        $rules = array_fill_keys(self::INSTALLER_PLUGINS, true);
        $rules['*'] = false;

        return $rules;
    }

    /**
     * The manifest copy Composer resolves from, carrying what does not belong in the customer's composer.json,
     * beside it inside the mount so the build container and the account see one file.
     *
     * @see runtimeManifest()
     */
    public const RUNTIME_MANIFEST_FILE = '.pa-runtime-composer.json';

    /** Reserved for a copy of the client's `composer.lock` beside {@see RUNTIME_MANIFEST_FILE} (ADR-0001). */
    public const RUNTIME_LOCK_FILE = '.pa-runtime-composer.lock';

    /**
     * Points Composer at a manifest other than composer.json; a `-e` on the container's argv, so it reaches every
     * invocation in the step without shell quoting.
     */
    public const MANIFEST_ENV = 'COMPOSER';

    /**
     * The minor Composer's `platform.php` is pinned to (any patch), shared with {@see DindHostBuilder::composerInstallArgv()};
     * '' unless shaped like a minor.
     */
    public static function pinnedMinor(?string $phpVersion): string
    {
        if ($phpVersion === null || preg_match('/^\d+\.\d+$/', $phpVersion) !== 1) {
            return '';
        }

        return $phpVersion;
    }

    /**
     * composer.json with allow-plugins replaced by {@see allowPlugins()}, and without a lock (when `require` exists)
     * no require-dev, whose advisory-pruned pins block installs; decoded as objects so `{}` and lists round-trip.
     */
    public static function runtimeManifest(string $composerJson, ?string $composerLock = null): ?string
    {
        $decoded = json_decode($composerJson);
        if (! is_object($decoded)) {
            return null;
        }

        $locked = $composerLock !== null && trim($composerLock) !== '';
        if (! $locked && isset($decoded->{'require-dev'}) && isset($decoded->require) && is_object($decoded->require)) {
            unset($decoded->{'require-dev'});
        }

        if (! isset($decoded->config) || ! is_object($decoded->config)) {
            $decoded->config = new \stdClass;
        }
        $decoded->config->{'allow-plugins'} = (object) self::allowPlugins();

        $encoded = json_encode(
            $decoded,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );

        return $encoded === false ? null : $encoded;
    }

    /**
     * Whether a lockless build with nothing dropped copies its {@see RUNTIME_LOCK_FILE} back to composer.lock,
     * which container steps install from (contao).
     */
    public static function mirrorsRuntimeLock(string $composerJson, ?string $composerLock): bool
    {
        if ($composerLock !== null && trim($composerLock) !== '') {
            return false;
        }
        $decoded = json_decode($composerJson);

        return is_object($decoded)
            && ! (isset($decoded->{'require-dev'}) && isset($decoded->require) && is_object($decoded->require));
    }

    /**
     * The host's Composer cache for this project, beside the JS ones under its own directory. {@see ProjectCache}
     */
    public static function cacheDirFor(string $username): string
    {
        return ProjectCache::subdirFor($username, ProjectCache::COMPOSER);
    }

    /**
     * Where the running container caches Composer: under the account's home, the one path both daemons see,
     * which survives the `git clone` that wipes `~/project`; not {@see cacheDirFor()}.
     */
    public static function accountCacheDirFor(string $homeDir): string
    {
        $home = rtrim(trim($homeDir), '/');
        if (
            preg_match('#^(/[a-zA-Z0-9_.-]+)+\z#', $home) !== 1
            || str_contains($home, '/../')
            || str_ends_with($home, '/..')
        ) {
            throw new \InvalidArgumentException('Invalid account home directory for composer cache');
        }

        return $home.'/.cache/composer';
    }

    /**
     * The classmap directories a checkout may lack, on which the autoload dump throws (ILIAS), each once.
     * Only plain relative directory names, never the vendor dir.
     *
     * @return list<string>
     */
    public static function classmapDirs(?string $composerJson): array
    {
        $decoded = json_decode((string) $composerJson, true);
        $classmap = is_array($decoded) ? ($decoded['autoload']['classmap'] ?? null) : null;
        if (! is_array($classmap)) {
            return [];
        }
        $vendor = $decoded['config']['vendor-dir'] ?? 'vendor';
        $vendor = is_string($vendor) ? trim((string) preg_replace('#^(\./)+#', '', $vendor), '/') : 'vendor';

        $dirs = [];
        foreach ($classmap as $path) {
            if (! is_string($path)) {
                continue;
            }
            $path = trim((string) preg_replace('#^(\./)+#', '', trim($path)), '/');
            if ($path === ''
                || preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./-]*$#', $path) !== 1
                || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1
                || str_contains(basename($path), '.')
                || $path === $vendor
                || str_starts_with($path, $vendor.'/')
            ) {
                continue;
            }
            $dirs[] = $path;
        }

        return array_values(array_unique($dirs));
    }

    /**
     * What the host container's `sh -e` script runs: dependency steps, then asset steps, in order, since each needs the
     * last's output; a command is load-bearing unless marked `optional: true` with its own `|| true`.
     *
     * @param  bool  $hasComposer  the application ships a composer.json (osTicket does not)
     * @param  ?string  $phpVersion  the minor to pin the resolve to; null leaves the install as declared
     * @param  bool  $lockPhpContradicted  the lock pins a PHP its own packages reject, so the php requirement is not enforced
     * @param  bool  $pluginsRestricted  Composer reads the runtime manifest; see {@see runtimeManifest()}
     * @param  bool  $mirrorLock  copy the written lock to composer.lock; see {@see mirrorsRuntimeLock()}
     * @param  ?string  $composerJson  read for the classmap directories, the merge plugin and the artisan publishes
     */
    public static function steps(
        string $install,
        string $build,
        bool $hasComposer = false,
        ?string $phpVersion = null,
        bool $lockPhpContradicted = false,
        bool $pluginsRestricted = false,
        bool $mirrorLock = false,
        ?string $composerJson = null
    ): PhpBuildSteps {
        return new PhpBuildSteps(
            HostBuildCommands::steps($install),
            HostBuildCommands::steps($build, AssetPublish::buildSteps(self::composer($composerJson))),
            $hasComposer,
            self::pinnedMinor($phpVersion),
            $lockPhpContradicted,
            $pluginsRestricted,
            $mirrorLock,
            self::mergesManifests($composerJson),
            self::classmapDirs($composerJson),
        );
    }

    /** Whether $steps leave anything for the container to run. */
    public static function runsAnything(PhpBuildSteps $steps): bool
    {
        return $steps->install !== [] || $steps->hasComposer || $steps->build !== [];
    }

    /** @return array<string, mixed>|null */
    private static function composer(?string $composerJson): ?array
    {
        $decoded = json_decode((string) $composerJson, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** Whether composer.json requires {@see MERGE_PLUGIN}, without which its module manifests are never read. */
    public static function mergesManifests(?string $composerJson): bool
    {
        $decoded = json_decode((string) $composerJson, true);

        return is_array($decoded)
            && is_array($decoded['require'] ?? null)
            && array_key_exists(self::MERGE_PLUGIN, $decoded['require']);
    }

    /**
     * COMPOSER_HOME in /tmp, as the account's home is not mounted; a cache dir that exists either way; no progress
     * bars in a deploy log; no blocking on advisories, which Composer 2.9+ drops, so a lockless resolve finishes.
     *
     * @return array<string, string>
     */
    public static function environment(bool $withCache = true): array
    {
        return [
            'COMPOSER_HOME' => '/tmp/composer',
            'COMPOSER_CACHE_DIR' => $withCache ? PhpBaseImage::COMPOSER_CACHE_DIR : '/tmp/composer-cache',
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'COMPOSER_MAX_PARALLEL_HTTP' => '6',
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_NO_BLOCKING' => '1',
            'CI' => 'true',
        ];
    }

    /**
     * Where inside the mount the application lives: phpBB's `phpBB/` subtree is mounted at /app, so the build
     * works there too.
     */
    public static function workingDir(string $appRoot): string
    {
        $appRoot = trim($appRoot, '/');

        return $appRoot === '' ? '/app' : '/app/'.$appRoot;
    }
}
