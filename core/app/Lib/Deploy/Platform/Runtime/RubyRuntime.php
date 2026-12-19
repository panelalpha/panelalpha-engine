<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Dockerfile\ArchivedDebianSources;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\Ruby\Gemfile;

/**
 * Ruby, versioned by `.ruby-version`, then the repo's Dockerfile, then the Gemfile constraint's floor when violated.
 * A declared version outside `MINORS` is honoured: that list is what the host warms, not a whitelist.
 */
final class RubyRuntime implements Runtime
{
    /**
     * Minors the engine seeds into accounts, and the fallback for the catalogue's `versions`. A prewarm hint,
     * not a whitelist.
     */
    public const MINORS = ['3.2', '3.3', '3.4'];

    public const DEFAULT_MINOR = '3.3';

    /** The official ruby variant every Ruby image here is built from. */
    public const IMAGE_VARIANT = 'slim-bookworm';

    /** The project saying so directly; a Dockerfile states it for another target. */
    private const VERSION_FILE = '.ruby-version';

    /** @var list<string> */
    private const DOCKERFILES = ['Dockerfile', 'Dockerfile.prod'];

    /**
     * Both spellings a Dockerfile uses, `ARG RUBY_VERSION=` first: its FROM line then usually names no version.
     *
     * @var list<string>
     */
    private const DOCKERFILE_PATTERNS = [
        '/^\s*ARG\s+RUBY_VERSION\s*=\s*[\"\']?([0-9]+\.[0-9]+(?:\.[0-9]+)?)/mi',
        '/^FROM\s+\S*ruby:([0-9]+\.[0-9]+(?:\.[0-9]+)?)/mi',
    ];

    /**
     * The minors worth having on the host, oldest first.
     *
     * @return list<string>
     */
    public static function minors(): array
    {
        $configured = RuntimeImageCatalog::versions('ruby');

        return $configured === [] ? self::MINORS : $configured;
    }

    /** What a project that states no version gets. */
    public static function defaultMinor(): string
    {
        return RuntimeImageCatalog::defaultVersion('ruby') ?? self::DEFAULT_MINOR;
    }

    /**
     * The single answer to "which Ruby does this project get", for any directory: its callers are already
     * inside a Ruby deploy and need an image, not a verdict.
     */
    public static function imageFor(ProjectContext $context): string
    {
        return self::withGlibcFor(self::imageTag(self::versionFor($context)), $context);
    }

    /** $image, or its newer-glibc variant when it is a bookworm Ruby this project's gems cannot load on. */
    public static function withGlibcFor(string $image, ProjectContext $context): string
    {
        $newer = self::newerGlibcImage($image);

        return $newer !== null && self::needsNewerGlibc(Gemfile::of($context)) ? $newer : $image;
    }

    /**
     * The Debian 13 variant, glibc 2.41, for a lockfile whose prebuilt native library needs a newer glibc than
     * bookworm's 2.36: the extension then links, but fails to load at the app's first start.
     */
    public const NEWER_GLIBC_VARIANT = 'slim-trixie';

    /**
     * Gems whose Linux (gnu) prebuild needs glibc 2.38 from this version on => that version. libv8-node 24.12
     * references `__isoc23_strtoll`, so mini_racer exits with `undefined symbol: __isoc23_strtoll` on bookworm;
     * 24.1 does not.
     *
     * @var array<string, string>
     */
    private const NEWER_GLIBC_GEMS = ['libv8-node' => '24.12'];

    /**
     * Minor => its first release with a trixie image; Docker Hub has none for the releases before it.
     *
     * @var array<string, string>
     */
    private const NEWER_GLIBC_SINCE = ['3.2' => '3.2.9', '3.3' => '3.3.9', '3.4' => '3.4.5'];

    /** Whether Gemfile.lock resolves a gem whose prebuild cannot load on bookworm. */
    public static function needsNewerGlibc(Gemfile $gemfile): bool
    {
        foreach (self::NEWER_GLIBC_GEMS as $gem => $since) {
            $locked = $gemfile->lockedVersion($gem);
            if ($locked !== null && version_compare($locked, $since, '>=')) {
                return true;
            }
        }

        return false;
    }

    /**
     * `ruby:4.0.1-slim-bookworm` → `ruby:4.0.1-slim-trixie`; null for any other image, an operator's own included, and for a
     * Ruby that has no trixie image.
     */
    public static function newerGlibcImage(string $image): ?string
    {
        if (preg_match('#^(?:docker\.io/(?:library/)?)?ruby:([0-9][0-9.]*)-slim-bookworm$#', trim($image), $m) !== 1
            || ! self::hasNewerGlibcImage($m[1])) {
            return null;
        }

        return 'ruby:'.$m[1].'-'.self::NEWER_GLIBC_VARIANT;
    }

    private static function hasNewerGlibcImage(string $version): bool
    {
        if (version_compare($version, '4', '>=')) {
            return true;
        }
        $minor = implode('.', array_slice(explode('.', $version), 0, 2));
        $since = self::NEWER_GLIBC_SINCE[$minor] ?? null;

        return $since !== null && ($version === $minor || version_compare($version, $since, '>='));
    }

    /**
     * Minor => its first release with a bookworm image. Every later minor has one; the minors before 3.1 have none.
     *
     * @var array<string, string>
     */
    private const IMAGE_VARIANT_SINCE = ['3.1' => '3.1.4', '3.2' => '3.2.2'];

    /**
     * For a Ruby with no bookworm image: the older Debian variants, newest first, and per minor the first and last
     * release Docker Hub publishes in each (read from its tag list on 2026-12-19). Both releases are past end of
     * life, so the image's apt sources are pointed at the archive ({@see ArchivedDebianSources}).
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const OLDER_VARIANTS = [
        'slim-bullseye' => [
            '2.6' => ['2.6.8', '2.6.10'], '2.7' => ['2.7.4', '2.7.8'], '3.0' => ['3.0.2', '3.0.7'],
            '3.1' => ['3.1.0', '3.1.7'], '3.2' => ['3.2.0', '3.2.9'],
        ],
        'slim-buster' => [
            '2.4' => ['2.4.6', '2.4.10'], '2.5' => ['2.5.5', '2.5.9'], '2.6' => ['2.6.3', '2.6.10'],
            '2.7' => ['2.7.0', '2.7.8'], '3.0' => ['3.0.0', '3.0.7'], '3.1' => ['3.1.0', '3.1.4'], '3.2' => ['3.2.0', '3.2.2'],
        ],
    ];

    /**
     * The image for a Ruby version: the catalogue's `from` (`ruby:{version}-slim-bookworm` as shipped), or, for a
     * Ruby released before bookworm images existed (2.x, 3.0, 3.1.0-3.1.3, 3.2.0-3.2.1), the official tag of the
     * newest older variant that has it.
     */
    public static function imageTag(string $version): string
    {
        $stock = 'ruby:'.$version.'-'.self::IMAGE_VARIANT;
        $from = RuntimeImageCatalog::spec('ruby', $version)?->from ?? $stock;

        // Only the official bookworm tag moves; an image the operator configured is theirs.
        return $from === $stock ? 'ruby:'.$version.'-'.self::variantFor($version) : $from;
    }

    /** IMAGE_VARIANT unless Docker Hub has no bookworm image of $version but an older variant does. */
    public static function variantFor(string $version): string
    {
        if (preg_match('/^(\d+\.\d+)(?:\.\d+)?$/', $version, $m) !== 1 || self::hasImageVariant($version, $m[1])) {
            return self::IMAGE_VARIANT;
        }
        foreach (self::OLDER_VARIANTS as $variant => $published) {
            [$first, $last] = $published[$m[1]] ?? [null, null];
            if ($first !== null && ($version === $m[1]
                || (version_compare($version, $first, '>=') && version_compare($version, $last, '<=')))) {
                return $variant;
            }
        }

        return self::IMAGE_VARIANT;
    }

    private static function hasImageVariant(string $version, string $minor): bool
    {
        if (version_compare($minor, '3.1', '<')) {
            return false;
        }
        $since = self::IMAGE_VARIANT_SINCE[$minor] ?? null;

        return $since === null || $version === $minor || version_compare($version, $since, '>=');
    }

    /**
     * The Bundler a build on this Ruby has to install for $gemfile, or null when the image's own will do. RubyGems
     * switches to the lockfile's `BUNDLED WITH` by itself from 3.3 (Ruby 3.1) on; before that Ruby 2.6 refuses
     * to run a Bundler older than the lock's, and 2.7's 2.1.4 resolves a lock from a newer one wrongly (it takes
     * ffi's musl prebuild, which needs Ruby 3.0).
     */
    public static function lockedBundler(string $version, Gemfile $gemfile): ?string
    {
        if (preg_match('/^\d+(?:\.\d+){0,2}$/', $version) !== 1 || version_compare($version, '3.1', '>=')) {
            return null;
        }

        return $gemfile->bundledWith();
    }

    /** What a project that names no version gets. */
    public const IMAGE = 'ruby:'.self::DEFAULT_MINOR.'-slim-bookworm';

    public function id(): string
    {
        return 'ruby';
    }

    /**
     * Only a project with a Gemfile is Ruby's. A stated version the Gemfile rejects, which bundler refuses,
     * moves to its floor; the log carries both the declaration and the constraints.
     */
    public function resolve(ProjectContext $context): ?Requirement
    {
        if (! $context->hasFile('gemfile')) {
            return null;
        }

        [$version, $source, $raw] = self::statedVersion($context);
        $constraints = Gemfile::of($context)->rubyConstraints();

        if ($constraints !== [] && ! self::satisfies($version, $constraints)) {
            $required = self::lowestAllowed($constraints);
            if ($required !== null) {
                return new Requirement('ruby', $required, implode(', ', $constraints), 'Gemfile ruby directive');
            }
        }

        return new Requirement(
            'ruby',
            $version,
            implode(', ', array_filter(array_merge([$raw], $constraints))),
            $source ?? 'engine default'
        );
    }

    /**
     * What the project states, where, and verbatim, before the Gemfile has a say; the verbatim form lets a log
     * showing our `3.3.0` be checked against the file's `ruby-3.3.0`.
     *
     * @return array{0: string, 1: ?string, 2: string}
     */
    private static function statedVersion(ProjectContext $context): array
    {
        $declared = $context->contents(self::VERSION_FILE);
        if (is_string($declared) && trim($declared) !== '') {
            return [self::normalize($declared), self::VERSION_FILE, trim($declared)];
        }

        $fromDockerfile = self::versionFromDockerfile($context);
        if ($fromDockerfile !== null) {
            return [$fromDockerfile[0], $fromDockerfile[1], $fromDockerfile[0]];
        }

        return [self::defaultMinor(), null, ''];
    }

    /**
     * Does this version satisfy every constraint the Gemfile wrote?
     *
     * @param  list<string>  $constraints
     */
    private static function satisfies(string $version, array $constraints): bool
    {
        foreach ($constraints as $constraint) {
            if (! self::satisfiesOne($version, $constraint)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `~> 3` and `~> 3.2` allow 3.x and `~> 3.2.1` 3.2.x, as RubyGems defines them; an exact pin matches
     * by prefix, as bundler means it. Unrecognised syntax never vetoes a version.
     */
    private static function satisfiesOne(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);

        if (preg_match('/^~>\s*(\d+(?:\.\d+){0,2})$/', $constraint, $m) === 1) {
            $parts = explode('.', $m[1]);
            if (count($parts) > 1) {
                array_pop($parts);
            }
            $prefix = implode('.', $parts);

            return version_compare($version, $m[1], '>=')
                && str_starts_with($version.'.', $prefix.'.');
        }

        if (preg_match('/^(>=|<=|>|<|!=|=)?\s*(\d+(?:\.\d+){0,2})$/', $constraint, $m) === 1) {
            $operator = $m[1] !== '' ? $m[1] : '=';
            if ($operator === '=') {
                return $version === $m[2] || str_starts_with($version.'.', $m[2].'.');
            }

            return version_compare($version, $m[2], $operator);
        }

        return true;
    }

    /**
     * The lowest version the constraints allow, or null; a `>=`/`~>` `X.Y.0` floor collapses to `X.Y`,
     * since Docker Hub prunes a line's oldest patch first.
     *
     * @param  list<string>  $constraints
     */
    private static function lowestAllowed(array $constraints): ?string
    {
        foreach ($constraints as $constraint) {
            $constraint = trim($constraint);
            if (preg_match('/^(>=|~>|=)?\s*(\d+(?:\.\d+){0,2})$/', $constraint, $m) !== 1) {
                continue;
            }

            if (($m[1] === '>=' || $m[1] === '~>') && self::isMinorFloor($m[2])) {
                return substr($m[2], 0, (int) strrpos($m[2], '.'));
            }

            return $m[2];
        }

        return null;
    }

    /** Whether this is `X.Y.0` — the first patch of a minor line. */
    private static function isMinorFloor(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.0$/', $version) === 1;
    }

    public function image(Requirement $requirement): string
    {
        return self::imageTag($requirement->version);
    }

    /**
     * The version this project gets, Gemfile constraint included, sharing `statedVersion()` with `resolve()`
     * so recipe and deploy agree; unlike resolve() it answers for a project that is not Ruby.
     */
    public static function versionFor(ProjectContext $context): string
    {
        [$version] = self::statedVersion($context);
        $constraints = Gemfile::of($context)->rubyConstraints();

        if ($constraints !== [] && ! self::satisfies($version, $constraints)) {
            return self::lowestAllowed($constraints) ?? $version;
        }

        return $version;
    }

    /** "ruby-3.3.0", "3.3.0 # pinned": rbenv and rvm write the prefix, and ruby:ruby-3.3.0 is no tag. */
    private static function normalize(string $raw): string
    {
        $version = trim(explode("\n", $raw)[0]);
        $version = preg_replace('/^ruby-/i', '', $version) ?? $version;

        return preg_replace('/\s+.*/', '', $version) ?? $version;
    }

    /**
     * @return array{0: string, 1: string}|null the version and the file it came from
     */
    private static function versionFromDockerfile(ProjectContext $context): ?array
    {
        foreach (self::DOCKERFILES as $name) {
            $contents = $context->contents($name);
            if ($contents === null) {
                continue;
            }
            foreach (self::DOCKERFILE_PATTERNS as $pattern) {
                if (preg_match($pattern, $contents, $matches) === 1) {
                    return [$matches[1], $name];
                }
            }
        }

        return null;
    }

    public function defaultRequirement(): Requirement
    {
        return new Requirement('ruby', self::defaultMinor(), '', 'engine default');
    }

    /**
     * @return list<string>
     */
    public function supportedVersions(): array
    {
        return self::minors();
    }
}
