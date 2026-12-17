<?php

namespace App\System\Project\Dind\Inner;

use App\Lib\Deploy\CacheManager\BuiltImage;
use App\Lib\Deploy\CacheManager\ImageTransfer;
use App\Lib\Deploy\CacheManager\OperatorBaseImages;
use App\Lib\Deploy\CacheManager\RailpackCache;
use App\Lib\Deploy\CacheManager\RegistryImageConfig;
use App\Lib\Deploy\Compose\ComposeImageRefs;
use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Dind\DindImageStore;
use App\Lib\Deploy\EnvFile;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Models\OperatorImage;
use App\System\Privileged;
use App\System\Project\Dind;
use App\System\Project\Dind\InnerDocker;

/**
 * Getting images into the inner daemon before a build or `compose up` asks.
 *
 * Every route is a registry pull; {@see DindImageStore::seedCommand()} has the
 * order. Nothing here is required for correctness: `compose up` pulls whatever
 * is still missing.
 */
class ImageSeeding
{
    private const PARALLEL_SEED_TIMEOUT_SECONDS = 900;

    private const SEED_TIMEOUT_SECONDS = 600;

    private InnerDocker $inner;

    private bool $registryConfigChecked = false;

    public function __construct(InnerDocker $inner)
    {
        $this->inner = $inner;
    }

    /** Ensure recipe base images are in the inner daemon. */
    public function preloadFramework(?string $strategy = null, ?string $runtime = null): void
    {
        $images = Images::preloadImagesFor(
            $strategy,
            $runtime,
            $this->inner->dind()->userAppDirPath()
        );
        foreach ($images as $image) {
            if (! is_string($image) || $image === '' || ! ImageTransfer::isSafeImageRef($image)) {
                continue;
            }
            $this->ensureCurrent($image);
        }
    }

    /**
     * Get the images a Railpack build needs into the account before `docker buildx build` runs there, so the
     * nested daemon does not pull them through the account's NAT. The list comes from the plan railpack wrote
     * ({@see RailpackCache::preloadImages()}). Railpack's images live on ghcr.io, which registry-proxy does not
     * mirror, so the host fetches each once and accounts pull it from the cache registry.
     *
     * @param  list<string>  $images
     */
    public function preloadRailpack(array $images): void
    {
        foreach ($images as $image) {
            if (! RailpackCache::isRailpackImage($image)) {
                $this->ensure($image);
            } elseif (! $this->hasImage($image)) {
                $this->runSeed($image, $this->inner->imageStore()->seedThroughHostCommand(
                    $this->inner->dind()->engineAccount(),
                    $image
                ));
            }
        }
    }

    /** Sidecars (mysql, redis, …), before `compose up` pulls them one at a time. */
    public function preloadCompose(string $composePath): void
    {
        $images = $this->composeImages($composePath);
        if ($images === []) {
            return;
        }

        // Several at once finish far sooner than one after another, but only
        // where the host can take it: on a 2-core VPS this resolves to 1.
        $concurrency = $this->seedConcurrency(count($images));
        if ($concurrency <= 1) {
            foreach ($images as $image) {
                $this->ensure($image);
            }

            return;
        }

        // A private image is pulled on its own below, with the project's login.
        $login = $this->inner->dind()->registryLogin();
        $this->seedInParallel(
            array_values(array_filter($images, static fn (string $image): bool => ! $login->covers($image))),
            $concurrency
        );

        // Whatever the parallel pass missed still has to be there. Each check
        // is a round-trip into the account, so ask the inner daemon once for
        // everything it holds rather than once per image.
        $present = $this->presentImages();
        foreach ($images as $image) {
            if (! in_array($image, $present, true)) {
                $this->ensure($image);
            }
        }
    }

    /**
     * Fetches the operator images $composePath builds FROM out of the cache
     * registry, so BuildKit finds them instead of asking Docker Hub.
     */
    public function preloadOperatorBases(string $composePath): void
    {
        foreach ($this->operatorBasesFor($composePath) as $image) {
            $this->runSeed($image, $this->inner->imageStore()->operatorSeedCommand(
                $this->inner->dind()->engineAccount(),
                $image
            ));
        }
    }

    /**
     * The images the compose file at $composePath runs without building them
     * that this account still lacks: what `compose create` or `up` would go
     * to a registry for.
     *
     * @return list<string>
     */
    public function missingFrom(string $composePath): array
    {
        return array_values(array_filter(
            $this->composeImages($composePath),
            fn (string $image): bool => ! $this->hasImage($image)
        ));
    }

    /**
     * @return list<string>
     */
    private function composeImages(string $composePath): array
    {
        $contents = $this->composeContents($composePath);
        if ($contents === null) {
            return [];
        }

        $images = [];
        foreach (DeployCompose::imageRefs(
            $contents,
            activeProfiles: $this->activeProfiles(dirname($composePath).'/.env'),
            env: $this->interpolationEnv()
        ) as $image) {
            if (is_string($image) && $image !== '' && ImageTransfer::isSafeImageRef($image)) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /**
     * The `image:` values `compose up` would refuse before starting anything ({@see ComposeImageRefs}), read with the
     * same interpolation environment and profiles the preload uses.
     *
     * @return list<array{service: string, image: string, resolved: string, reason: string}>
     */
    public function unusableComposeImages(string $composePath): array
    {
        $contents = $this->composeContents($composePath);

        return $contents === null
            ? []
            : ComposeImageRefs::unusable($contents, $this->interpolationEnv(), $this->activeProfiles(dirname($composePath).'/.env'));
    }

    private function composeContents(string $composePath): ?string
    {
        $fs = $this->inner->dind()->system()->filesystem();
        if (! $fs->fileExists($composePath)) {
            return null;
        }
        $contents = $fs->fileGetContents($composePath);

        return is_string($contents) && $contents !== '' ? $contents : null;
    }

    /**
     * `wordpress:${WORDPRESS_VERSION:-latest}` names an image only once interpolated; unreadable it stays empty and
     * every reference behind a `$` is left to compose.
     *
     * @return array<string, list<?string>|string>
     */
    private function interpolationEnv(): array
    {
        try {
            return $this->inner->dind()->environment()->forInterpolation();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<string>
     */
    private function operatorBasesFor(string $composePath): array
    {
        $operatorRefs = OperatorImage::refs();
        $fs = $this->inner->dind()->system()->filesystem();
        if ($operatorRefs === null || $operatorRefs === [] || ! $fs->fileExists($composePath)) {
            return [];
        }
        $read = $this->projectFileReader();

        return OperatorBaseImages::neededBy(
            $composePath,
            (string) $read($composePath),
            $operatorRefs,
            $read,
            $this->activeProfiles(dirname($composePath).'/.env')
        );
    }

    /**
     * Our own images the compose file's builds start FROM: the shared Ruby, Python or PHP base a generated Dockerfile
     * names. The strategy picked it while the account held it, and the reclaim before a build (or after ENOSPC) then
     * prunes every image no container uses; the framework preload knows only the stock image it was built from, so
     * without this BuildKit asks Docker Hub for a tag that was never published there.
     */
    public function preloadBuiltBases(string $composePath): void
    {
        if (! $this->inner->dind()->system()->filesystem()->fileExists($composePath)) {
            return;
        }
        $read = $this->projectFileReader();
        $bases = OperatorBaseImages::buildBases(
            $composePath,
            (string) $read($composePath),
            $read,
            $this->activeProfiles(dirname($composePath).'/.env')
        );
        foreach ($bases as $image) {
            if (BuiltImage::isOurs($image) && ImageTransfer::isSafeImageRef($image)) {
                $this->ensure($image);
            }
        }
    }

    /** @return \Closure(string): ?string an absolute path to its contents, null when missing or unreadable */
    private function projectFileReader(): \Closure
    {
        $fs = $this->inner->dind()->system()->filesystem();

        return static function (string $path) use ($fs): ?string {
            try {
                $contents = $fs->fileExists($path) ? $fs->fileGetContents($path) : null;
            } catch (\Throwable) {
                return null;
            }

            return is_string($contents) ? $contents : null;
        };
    }

    /**
     * COMPOSE_PROFILES as `compose up` will read it from the project's .env;
     * none set means only unprofiled services start.
     *
     * @return list<string>
     */
    private function activeProfiles(string $envPath): array
    {
        $fs = $this->inner->dind()->system()->filesystem();
        $contents = $fs->fileExists($envPath) ? $fs->fileGetContents($envPath) : '';
        foreach (EnvFile::parse(is_string($contents) ? $contents : '') as $row) {
            if (($row['type'] ?? '') === 'variable' && ($row['key'] ?? '') === 'COMPOSE_PROFILES') {
                return array_values(array_filter(array_map('trim', explode(',', (string) ($row['value'] ?? '')))));
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $images
     */
    private function seedInParallel(array $images, int $concurrency): void
    {
        if ($images === []) {
            return;
        }
        $this->ensureRegistryConfig();
        $host = $this->inner->host();
        $host->logDim("Seeding {$concurrency} base images at a time");
        try {
            // bash, not sh: the script throttles with `jobs -rp` and `wait -n`,
            // which dash does not have. Under dash the cap would silently stop
            // applying and every image would be seeded at once.
            $host->cancellable(
                [
                    'bash',
                    '-c',
                    $this->inner->imageStore()->parallelImportCommand(
                        $this->inner->dind()->engineAccount(),
                        $images,
                        $concurrency
                    ),
                ],
                self::PARALLEL_SEED_TIMEOUT_SECONDS
            );
        } catch (\Exception $e) {
            $host->failDeployIfDiskFull($e->getMessage());
            $host->logInfo('Parallel image seed failed, falling back: '.$e->getMessage());
        }
    }

    /**
     * Every image tag the inner daemon already has, in one call.
     *
     * @return list<string>
     */
    private function presentImages(): array
    {
        try {
            $tags = $this->inner->dind()->accountDaemon()->imageTags();
        } catch (\Exception $e) {
            return [];
        }

        return array_values(array_filter($tags, static fn (string $t): bool => $t !== '' && $t !== '<none>:<none>'));
    }

    /**
     * How many seeds this host can run at once right now. Operator setting
     * wins; otherwise derived from cores, load and free memory so the same
     * code is safe on a minimum VPS and fast on a large one.
     */
    private function seedConcurrency(int $imageCount): int
    {
        $override = config('env.DIND_SEED_CONCURRENCY');
        $override = is_numeric($override) ? (int) $override : null;

        return ImageTransfer::concurrencyFor(
            ImageTransfer::parseCpuCount((string) @file_get_contents('/proc/cpuinfo')),
            ImageTransfer::parseLoadAvg((string) @file_get_contents('/proc/loadavg')),
            ImageTransfer::parseMemAvailableMb((string) @file_get_contents('/proc/meminfo')),
            $imageCount,
            $override
        );
    }

    /**
     * Ports an image declares in its own metadata, so an unfamiliar vendor image (myorg/our-postgres still says
     * 5432) is recognised. From the host store when it holds the image, otherwise from the registries.
     * Best-effort: nothing found means weaker evidence, not an error.
     *
     * @return list<int>
     */
    public function declaredImagePorts(string $image): array
    {
        if ($image === '' || ! ImageTransfer::isSafeImageRef($image)) {
            return [];
        }

        try {
            $output = $this->inner->dind()->system()->exec(
                $this->inner->imageStore()->hostImageExposedPortsArgv($image),
                [],
                30
            );
        } catch (\Exception $e) {
            return $this->registryImageConfig()->exposedPorts($image);
        }

        return ImageTransfer::parseExposedPorts(is_string($output) ? $output : '');
    }

    /**
     * The `KEY=value` lines $image sets for itself: from the account when it
     * holds the image, otherwise from the registries. Empty when neither says.
     *
     * @return list<string>
     */
    public function imageEnvironment(string $image): array
    {
        if ($image === '' || ! ImageTransfer::isSafeImageRef($image)) {
            return [];
        }

        try {
            $held = $this->inner->dind()->accountDaemon()->image($image, 30);
        } catch (\Exception) {
            $held = null;
        }
        if ($held === null) {
            return $this->registryImageConfig()->environment($image);
        }
        $env = $held['Config']['Env'] ?? null;

        return is_array($env) ? array_values(array_filter($env, 'is_string')) : [];
    }

    /** What the registries say about an image neither the host nor the account holds. */
    protected function registryImageConfig(): RegistryImageConfig
    {
        return new RegistryImageConfig;
    }

    public function ensure(string $image): void
    {
        if (! $this->hasImage($image)) {
            $this->fetch($image);
        }
    }

    /**
     * {@see ensure()} for a base image the engine picks itself, such as
     * `node:22-bookworm-slim` or `nginx:alpine`. Its tag moves with every
     * upstream patch release, security fixes included, and nothing else
     * refreshes the account's copy, so one it already holds is pulled again.
     * A failed pull keeps that copy and the deploy goes on.
     */
    public function ensureCurrent(string $image): void
    {
        if (! $this->hasImage($image)) {
            $this->fetch($image);

            return;
        }
        if (! DindImageStore::followsUpstream($image) || $this->inner->dind()->registryLogin()->covers($image)) {
            return;
        }

        $host = $this->inner->host();
        try {
            $output = $this->inner->dind()->system()->exec(
                $this->inner->imageStore()->refreshCommand($this->inner->dind()->engineAccount(), $image),
                [],
                self::SEED_TIMEOUT_SECONDS
            );
        } catch (\Exception $e) {
            $host->failDeployIfDiskFull($e->getMessage());
            $host->logDim("Could not refresh base image {$image}, using the copy this account has: ".trim($e->getMessage()));

            return;
        }

        $line = trim((string) $output);
        if (str_starts_with($line, 'Updated')) {
            $host->logInfo($line);
        } elseif ($line !== '') {
            $host->logDim($line);
        }
    }

    private function fetch(string $image): void
    {
        // Ours, and never on a public registry: the cache registry, the host,
        // or a rebuild. Which images those are comes from the catalogue.
        if (BuiltImage::isOurs($image)) {
            if (! $this->provideBuiltImage($image)) {
                $this->inner->host()->logInfo(
                    "Base image {$image} is one of ours and is not on this host; continuing without it"
                );
            }

            return;
        }

        $this->seed($image, false);
    }

    /**
     * From the cache registry, or from the host through it. What a shared base
     * tries before anything is built.
     */
    public function provideFromStores(string $image): bool
    {
        return $this->seed($image, true);
    }

    /**
     * Get one of our own images into the account: from the registry or the host if either has it, by rebuilding it
     * if we can, otherwise not at all. A variant tag's `-x…` suffix is a hash of what it bakes in, so it cannot be
     * rebuilt from the tag; {@see SharedBaseImages::ensurePhp()} rebuilds it properly.
     */
    private function provideBuiltImage(string $image): bool
    {
        if ($this->seed($image, true)) {
            return true;
        }

        if (! BuiltImage::isRebuildableFromTag($image)) {
            return false;
        }

        $source = BuiltImage::sourceImage($image);
        if ($source === null) {
            return false;
        }

        return match (BuiltImage::runtimeFor($image)) {
            'php' => $this->inner->bases()->providePhp($image, $source),
            // Ruby's Dockerfile is its apt package list, which lives in the
            // same one-way fingerprint as PHP's extras: loaded, never rebuilt.
            default => false,
        };
    }

    /**
     * Run the seed ladder for one image and log the line saying where it came from.
     *
     * One of our shared images is announced once: "Using shared base image",
     * or nothing when it is not built yet, because the caller then says it is
     * building it. Only a real failure is a warning.
     */
    private function seed(string $image, bool $ours): bool
    {
        // An image the project logs in for is pulled straight into the account.
        $login = $this->inner->dind()->registryLogin();
        $private = ! $ours && $login->covers($image);

        return $this->runSeed($image, $this->inner->imageStore()->seedCommand(
            $this->inner->dind()->engineAccount(),
            $image,
            $ours,
            $private,
            $private ? $login->configDir() : null
        ), $ours);
    }

    /** $ours: one of our shared images, logged as "Using shared base image". */
    private function runSeed(string $image, string $command, bool $ours = false): bool
    {
        $this->ensureRegistryConfig();
        $host = $this->inner->host();
        // Opens the image_transfer span; the ladder's own line closes it. Dim for
        // a shared image, whose one line is the outcome.
        $fetching = "Fetching base image {$image}";
        $ours ? $host->logDim($fetching) : $host->logInfo($fetching);
        try {
            $output = $this->inner->dind()->system()->exec($command, [], self::SEED_TIMEOUT_SECONDS);
        } catch (\Exception $e) {
            $host->failDeployIfDiskFull($e->getMessage());
            if ($ours && trim($e->getMessage()) === DindImageStore::NOT_BUILT_HERE) {
                return false;
            }
            $host->logWarn(self::seedFailure($image, $e->getMessage()));

            return false;
        }

        $line = trim((string) $output);
        $present = $this->hasImage($image);
        if ($ours && $present) {
            $host->logInfo(self::usingShared($image, $line));
        } elseif (! $ours && $line !== '') {
            $host->logInfo($line);
        }

        return $present;
    }

    /** The one line for a shared image the account now has, naming where it came from. */
    public static function usingShared(string $image, string $seedLine): string
    {
        $from = match (true) {
            str_contains($seedLine, 'from the host') => ' (from this host)',
            str_contains($seedLine, 'from the cache registry') => ' (from the cache registry)',
            default => '',
        };

        return "Using shared base image {$image}{$from}";
    }

    /**
     * One line naming the image and why. The seed script ends on its own
     * "Could not get <image> into the account", after whatever the failing
     * step printed, so that sentence leads once and the rest is the reason.
     */
    public static function seedFailure(string $image, string $error): string
    {
        $said = "Could not get {$image} into the account";
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $error) ?: []),
            static fn (string $line): bool => $line !== '' && $line !== $said
        ));

        return $lines === [] ? $said : $said.': '.implode(' ', $lines);
    }

    /**
     * Once per deploy, on the first image question. {@see Dind::rewriteDaemonJsonInPlace()} keeps the inode the
     * account's bind mount serves, so a SIGHUP to its dockerd picks the change up without a restart. An account
     * without that mount gets the plain render {@see Dind::setupDaemonJson()} writes, and the mount when it is
     * next recreated.
     */
    private function ensureRegistryConfig(): void
    {
        if ($this->registryConfigChecked) {
            return;
        }
        $this->registryConfigChecked = true;

        $dind = $this->inner->dind();
        $fs = $dind->system()->filesystem();
        $path = $dind->daemonJsonPath();
        $rendered = $dind->daemonJsonContents();

        try {
            $current = $fs->fileExists($path) ? $fs->fileGetContents($path) : null;
            if ($current === $rendered) {
                return;
            }

            if (! $this->daemonConfigMounted()) {
                // No bind mount to keep live: a plain, symlink-safe render,
                // which is what this account gets when it is next recreated
                // either way. Nothing to signal -- its own init script is
                // what applies this on its own next boot.
                $dind->setupDaemonJson();

                return;
            }

            // Mounted: write the existing inode in place so the running
            // container's view changes too, then HUP its dockerd to read it.
            if (! $dind->rewriteDaemonJsonInPlace()) {
                return;
            }
            $this->reloadDaemon();
            $this->inner->host()->logInfo('Pointed this account\'s Docker at the engine\'s image registries');
        } catch (\Exception $e) {
            // Not fatal: public images still come straight from their registries.
            $this->inner->host()->logDim('Could not update this account\'s registry settings: '.trim($e->getMessage()));
        }
    }

    /** Whether the running container already binds daemon.json from the host, or still carries its own. */
    private function daemonConfigMounted(): bool
    {
        try {
            $mounted = $this->inner->dind()->system()->exec(
                Privileged::accountContainer($this->inner->dind()->username())->daemonConfigMounted(),
                [],
                15
            );
        } catch (\Exception $e) {
            return false;
        }

        return trim((string) $mounted) === '1';
    }

    /** SIGHUP to the account's own dockerd, which then rereads the daemon.json just written. */
    private function reloadDaemon(): void
    {
        $this->inner->dind()->system()->exec(
            Privileged::accountContainer($this->inner->dind()->username())->reloadDaemon(),
            [],
            15
        );
    }

    public function hasImage(string $image): bool
    {
        // Every deploy asks this first, even when each image is already there.
        $this->ensureRegistryConfig();

        return $this->inner->dind()->accountDaemon()->hasImage($image, 30);
    }
}
