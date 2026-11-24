<?php

namespace App\Console\Commands\System;

use App\Lib\Deploy\CacheManager\BuildCache;
use App\Lib\Deploy\CacheManager\BuiltImage;
use App\Lib\Deploy\CacheManager\CacheRegistry;
use App\Lib\Deploy\CacheManager\CacheRegistryLock;
use App\Lib\Deploy\CacheManager\HostPrewarmPlan;
use App\Lib\Deploy\CacheManager\ImageTransfer;
use App\Lib\Deploy\CacheManager\OperatorImages;
use App\Lib\Deploy\CacheManager\RegistryImageConfig;
use App\Lib\Deploy\Dind\AccountImage;
use App\Lib\Deploy\Dind\DindImageStore;
use App\Lib\Deploy\Engine\EngineFactory;
use App\Models\OperatorImage;
use App\System;
use App\System\Privileged;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Warm the host image cache so no customer deploy pays a first-use penalty,
 * then publish it to panelalpha-cache-registry, where accounts pull from.
 *
 * The account image is warmed on every host first, outside the budget, and is
 * never published.
 *
 * `--refresh` (the weekly schedule) also rebuilds or re-pulls what is already
 * here, one image at a time, so the registry never holds anything older than a
 * week, and then keeps only the catalogue and operator images ({@see OperatorImage}):
 * other tags are removed and garbage-collected under a lock deploy-time pushes also take.
 * A run without it, such as the one an install or an update starts, removes nothing.
 *
 * What may be warmed and in what order comes from `config/core/images.yaml`;
 * what is, from `DEPLOY_PREWARM_IMAGES` (`pae configure prewarm`, empty by
 * default). Disk is the binding constraint on a VPS, so the plan is cut off by
 * a budget and a reserve, and both are enforced against measurements rather than estimates:
 * an image's download size decides whether to attempt it, and the free space
 * it actually consumed decides whether to attempt the next one.
 */
class PrewarmImages extends Command
{
    /** The old spelling still answers, so nothing scripted against it breaks. */
    protected $aliases = ['system:prewarm-images'];

    protected $signature = 'system:image:prewarm
        {--dry-run : Print the plan and exit}
        {--budget= : Max disk to spend, e.g. 6G ("none" for unlimited; default DEPLOY_PREWARM_BUDGET, then images.yaml)}
        {--reserve= : Free space to leave untouched, e.g. 10G (default DEPLOY_PREWARM_RESERVE, then images.yaml)}
        {--runtimes= : Comma-separated subset, e.g. php,node,static}
        {--keep-build-cache : Do not prune the buildx cache afterwards}
        {--keep-unused : Never drop a current image, even when free space is under the reserve}
        {--refresh : Rebuild and re-pull catalogue images that are already present}';

    protected $description = 'Prebuild and pull the base images deploys need, within a disk budget';

    private float $operatorRefreshStartedAt = 0.0;

    public function handle(): int
    {
        $system = new System;

        try {
            [$budget, $reserve] = $this->diskLimits();
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $runtimes = $this->requestedRuntimes();
        $unknown = array_diff(array_map('strtolower', $runtimes), self::knownRuntimes());
        if ($unknown !== []) {
            $this->error('Unknown runtime in --runtimes: '.implode(', ', $unknown).'. Known: '.implode(', ', self::knownRuntimes()).'.');

            return 1;
        }

        $available = $this->availableBytes($system);
        if ($available === null) {
            $this->error('Could not read free space on the Docker data root.');

            return 1;
        }

        $present = $this->presentImages($system);
        $present = $this->dropStaleBaseImages($system, $present);
        $present = $this->dropSupersededAccountImages($system, $present);
        $available = $this->availableBytes($system) ?? $available;
        $present = $this->reclaimUnderPressure(
            $system,
            $present,
            $available,
            $reserve,
            HostPrewarmPlan::catalog($runtimes)
        );
        $available = $this->availableBytes($system) ?? $available;

        $catalog = HostPrewarmPlan::catalog($runtimes);
        $items = [...HostPrewarmPlan::required(), ...$catalog];
        $plan = HostPrewarmPlan::select(
            $items,
            $this->plannedSizes($system, $items, $present),
            $available,
            $reserve,
            $budget,
            $present
        );

        $this->line(sprintf(
            'Free %s, reserve %s, budget %s → spendable %s',
            HostPrewarmPlan::formatBytes($available),
            HostPrewarmPlan::formatBytes($reserve),
            $budget === null ? 'none' : HostPrewarmPlan::formatBytes($budget),
            HostPrewarmPlan::formatBytes($plan['spendable'])
        ));

        if ($catalog === []) {
            $this->line('No image is selected for prewarming; deploys build or pull what they need. Select some with `pae configure prewarm`.');
        }

        $this->renderPlan($plan);

        if ($this->option('dry-run')) {
            return 0;
        }

        [$built, $failed] = $plan['selected'] === []
            ? [0, 0]
            : $this->warmAll($system, $plan['selected'], $reserve, $budget);
        if ($this->option('refresh')) {
            $present = array_filter($plan['skipped'], static fn (array $i): bool => $i['reason'] === 'already present');
            [$refreshed, $refreshFailed] = $this->refreshAll($system, array_values($present));
            $built += $refreshed;
            $failed += $refreshFailed;
            if ($runtimes === []) {
                $this->refreshOperatorImages();
            }
        }

        if (! $this->option('keep-build-cache')) {
            $this->pruneBuildCache($system);
        }

        $this->info($built + $failed === 0
            ? 'Nothing to warm.'
            : "Warmed {$built} image(s)".($failed > 0 ? ", {$failed} failed" : ''));

        $this->publish($system, $catalog);
        if ($this->trimsRegistry($runtimes)) {
            $this->trimRegistry($system, $catalog);
        }

        return 0;
    }

    /**
     * Rebuild or re-pull images the host already has, strictly one at a time,
     * and drop the image each one replaced.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{int, int} refreshed and failed
     */
    private function refreshAll(System $system, array $items): array
    {
        $done = 0;
        $failed = 0;
        foreach ($items as $item) {
            $ref = (string) $item['ref'];
            $before = $this->imageId($system, $ref);
            $this->line("↻ {$item['kind']} {$ref}");
            $started = microtime(true);
            if (! $this->warmOne($system, $item, true)) {
                $failed++;
                $this->warn('  refresh failed, keeping the current image');

                continue;
            }
            $done++;
            $after = $this->imageId($system, $ref);
            $changed = $before !== null && $after !== null && $before !== $after;
            if ($changed) {
                try {
                    $system->exec(Privileged::docker()->removeImages($before), [], 120);
                } catch (\Exception $e) {
                    // Still in use by a container; the next prune gets it.
                }
            }
            $this->info(sprintf(
                '  %s in %ds',
                $changed ? 'updated' : 'unchanged',
                (int) round(microtime(true) - $started)
            ));
        }

        return [$done, $failed];
    }

    /**
     * Renew every operator image the way its source says, one at a time. A
     * failure keeps what the cache registry already holds.
     */
    private function refreshOperatorImages(): void
    {
        if (! OperatorImages::make()->refreshAll($this->reportOperatorRefresh(...))) {
            $this->warn('Could not read the operator images; none refreshed.');
        }
    }

    private function reportOperatorRefresh(OperatorImage $image, string $step, ?string $error): void
    {
        match ($step) {
            OperatorImages::REFRESH_SKIPPED => $this->line("↷ operator {$image->ref}: being changed, skipped"),
            OperatorImages::REFRESH_STARTED => $this->startOperatorRefresh($image),
            OperatorImages::REFRESH_FAILED => $this->warn('  refresh failed, the cache registry keeps the current image: '.Str::limit(trim((string) $error), 300)),
            default => $this->info(sprintf(
                '  %s in %ds',
                $step === OperatorImages::REFRESH_RENEWED ? 'refreshed' : 'kept, not on the host',
                (int) round(microtime(true) - $this->operatorRefreshStartedAt)
            )),
        };
    }

    private function startOperatorRefresh(OperatorImage $image): void
    {
        $this->line("↻ operator {$image->source} {$image->ref}");
        $this->operatorRefreshStartedAt = microtime(true);
    }

    private function imageId(System $system, string $ref): ?string
    {
        try {
            $id = trim((string) $system->exec(Privileged::docker()->imageId($ref), [], 60));
        } catch (\Exception $e) {
            return null;
        }

        return $id !== '' ? $id : null;
    }

    /**
     * Push every catalogue image the host has to the cache registry, where
     * accounts pull it from without asking the host.
     *
     * @param  list<array<string, mixed>>  $catalog
     */
    private function publish(System $system, array $catalog): void
    {
        if (! $this->registryRunning($system)) {
            $this->warn('panelalpha-cache-registry-writer is not running; nothing published.');

            return;
        }

        $have = array_flip($this->presentImages($system));
        $store = EngineFactory::default()->images();
        $published = 0;
        foreach ($catalog as $item) {
            $ref = (string) $item['ref'];
            if (! isset($have[$ref])) {
                continue;
            }
            try {
                $system->exec($store->hostPublishCommand($ref), [], 1800);
                $published++;
            } catch (\Exception $e) {
                $this->warn("Could not publish {$ref}: ".trim($e->getMessage()));
            }
        }

        $this->info("Published {$published} image(s) to the cache registry");
    }

    /**
     * Only the weekly refresh trims, and never to a subset of the catalogue: an install's or an update's run would
     * delete every image deploys pushed, and a subset everything else.
     *
     * @param  list<string>  $runtimes
     */
    private function trimsRegistry(array $runtimes): bool
    {
        return $runtimes === [] && (bool) $this->option('refresh');
    }

    /**
     * Keeps the catalogue, operator images and build caches ({@see BuildCache}); garbage-collect also frees
     * layers a refresh left under a re-pushed tag. Nothing goes when the operator's images cannot be read.
     *
     * @param  list<array<string, mixed>>  $catalog
     */
    private function trimRegistry(System $system, array $catalog): void
    {
        if (! $this->registryRunning($system)) {
            return;
        }

        $operatorRefs = OperatorImage::refs();
        if ($operatorRefs === null) {
            $this->warn('Could not read the operator images; leaving the cache registry as it is.');

            return;
        }

        $keep = array_merge(
            array_map(static fn (array $item): string => (string) $item['ref'], $catalog),
            $operatorRefs
        );
        if (! CacheRegistryLock::exclusive(fn () => $this->trimRegistryTo($system, $keep))) {
            $this->warn('Could not lock '.DindImageStore::pushLock().'; leaving the cache registry as it is.');
        }
    }

    /**
     * @param  list<string>  $keep
     */
    private function trimRegistryTo(System $system, array $keep): void
    {
        try {
            $registry = new CacheRegistry;
            $refs = $registry->refs();
            if ($refs === null) {
                $this->warn('Could not list the cache registry; leaving it as it is.');

                return;
            }

            $digests = [];
            foreach ($refs as $ref) {
                $digests[$ref] = $registry->digest($ref);
            }
            $keep = [...$keep, ...array_values(array_filter($refs, BuildCache::isCacheRef(...)))];
            foreach (CacheRegistry::unwanted($digests, $keep) as $ref) {
                $deleted = $registry->delete($ref, (string) $digests[$ref]);
                $this->line(($deleted ? 'removed from the cache registry: ' : 'could not remove: ').$ref);
            }

            $before = $this->registryBytes($system);
            $system->exec(DindImageStore::garbageCollectArgv(), [], 1800);
            $registry->removeEmptyRepositories($system);
            $after = $this->registryBytes($system);
            $this->info(sprintf(
                'Cache registry garbage-collected: %s → %s',
                HostPrewarmPlan::formatBytes($before),
                HostPrewarmPlan::formatBytes($after)
            ));
        } catch (\Exception $e) {
            $this->warn('Cache registry garbage-collect failed: '.trim($e->getMessage()));
        }
    }

    private function registryRunning(System $system): bool
    {
        try {
            return trim((string) $system->exec(
                Privileged::docker()->isRunning(DindImageStore::CACHE_REGISTRY_WRITER_CONTAINER),
                [],
                30
            )) === 'true';
        } catch (\Exception $e) {
            return false;
        }
    }

    private function registryBytes(System $system): ?int
    {
        try {
            $out = (string) $system->exec(
                Privileged::docker()->registryStorageKilobytes(DindImageStore::CACHE_REGISTRY_WRITER_CONTAINER),
                [],
                300
            );
        } catch (\Exception $e) {
            return null;
        }

        return is_numeric($kb = strtok($out, "\t ")) ? (int) $kb * 1024 : null;
    }

    /**
     * @return array{?int, int} budget (null = unlimited) and reserve, in bytes
     *
     * @throws \InvalidArgumentException when either option is unparseable
     */
    private function diskLimits(): array
    {
        $budgetOption = $this->stringOption('budget');
        $budget = $budgetOption !== null && strtolower($budgetOption) === 'none'
            ? null
            : (HostPrewarmPlan::parseBytes($budgetOption) ?? HostPrewarmPlan::budgetBytes());
        $reserve = HostPrewarmPlan::parseBytes($this->stringOption('reserve'))
            ?? HostPrewarmPlan::reserveBytes();

        return [$budget, $reserve];
    }

    /** @return list<string> */
    private static function knownRuntimes(): array
    {
        return array_values(array_unique(array_column([...HostPrewarmPlan::required(), ...HostPrewarmPlan::available()], 'runtime')));
    }

    /**
     * @return list<string>
     */
    private function requestedRuntimes(): array
    {
        $option = $this->stringOption('runtimes');

        return $option === null
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $option))));
    }

    /**
     * Warm each selected image, stopping on the first one the host cannot
     * afford.
     *
     * Both limits are checked against the filesystem rather than against the
     * plan: free space is re-read before every item, and what an image cost is
     * the space that actually disappeared when it landed. The download sizes
     * that shaped the plan are compressed and understate the cost by roughly
     * three times, so a budget enforced on them would overspend silently.
     *
     * @param  list<array<string, mixed>>  $selected
     * @return array{int, int} images warmed and images that failed
     */
    private function warmAll(System $system, array $selected, int $reserve, ?int $budget): array
    {
        $built = 0;
        $failed = 0;
        $spent = 0;
        foreach ($selected as $item) {
            $ref = (string) $item['ref'];

            $before = $this->availableBytes($system);
            if ($before !== null && $before <= $reserve) {
                $this->warn(sprintf(
                    'Stopping before %s: %s free against a %s reserve',
                    $ref,
                    HostPrewarmPlan::formatBytes($before),
                    HostPrewarmPlan::formatBytes($reserve)
                ));
                break;
            }
            $required = HostPrewarmPlan::isRequired($item);
            if (! $required && $budget !== null && $spent >= $budget) {
                $this->warn(sprintf(
                    'Stopping before %s: spent %s of a %s budget',
                    $ref,
                    HostPrewarmPlan::formatBytes($spent),
                    HostPrewarmPlan::formatBytes($budget)
                ));
                break;
            }

            $this->line("→ {$item['kind']} {$ref}");
            $started = microtime(true);
            if ($this->warmOne($system, $item)) {
                $built++;
                $after = $this->availableBytes($system);
                $cost = $before !== null && $after !== null ? max(0, $before - $after) : 0;
                $spent += $required ? 0 : $cost;
                $this->info(sprintf(
                    '  done in %ds, %s of disk',
                    (int) round(microtime(true) - $started),
                    HostPrewarmPlan::formatBytes($cost)
                ));
            } else {
                $failed++;
                $this->warn('  failed, leaving it to the first deploy that needs it');
            }
        }

        return [$built, $failed];
    }

    /**
     * What each image the plan might warm is expected to cost, keyed by ref.
     *
     * Two measurements, never an estimate. A pull is asked of our registries,
     * then of its own.
     * A build has no manifest until it exists, so it is priced at whatever an
     * earlier image of the same repository actually took on this host -- a
     * previous PHP base under an older recipe date is the same image with a
     * different extension list, and its size is the honest answer.
     *
     * Anything neither measurement reaches is absent from the result, which
     * {@see HostPrewarmPlan::select()} treats as "warm it, uncharged".
     *
     * @param  list<array<string, mixed>>  $catalog
     * @param  list<string>  $present
     * @return array<string, int>
     */
    private function plannedSizes(System $system, array $catalog, array $present): array
    {
        $have = array_flip($present);
        $onDisk = $this->presentImageSizes($system, $present);
        $registries = new RegistryImageConfig;
        $sizes = [];
        foreach ($catalog as $item) {
            $ref = (string) $item['ref'];
            if (isset($have[$ref])) {
                continue;
            }
            if ($item['kind'] === HostPrewarmPlan::KIND_BUILD) {
                $previous = $this->sizeOfSiblingImage($ref, $onDisk);
                if ($previous !== null) {
                    $sizes[$ref] = $previous;
                }

                continue;
            }
            $bytes = $registries->downloadBytes($ref) ?? $this->inspectedSize($system, $ref);
            if ($bytes !== null) {
                $sizes[$ref] = $bytes;
            }
        }

        return $sizes;
    }

    /**
     * Asked of the image's own registry by the docker CLI in core, which the
     * host daemon's mirror never sees: anonymous for Docker Hub. Only for what
     * neither of our registries could answer, e.g. a ghcr.io image not yet cached.
     */
    private function inspectedSize(System $system, string $ref): ?int
    {
        try {
            $out = $system->exec(Privileged::docker()->inspectManifest($ref), [], 60);
        } catch (\Exception $e) {
            return null;
        }

        return ImageTransfer::parseManifestSize(is_string($out) ? $out : '');
    }

    /**
     * The largest image already on the host under the same repository, which
     * is the closest thing to a measurement of what building $ref will cost.
     *
     * Largest rather than newest: `docker images` gives no ordering worth
     * trusting here, and over-stating the cost of a build only makes the plan
     * stop one image earlier than it had to.
     *
     * @param  array<string, int>  $onDisk
     */
    private function sizeOfSiblingImage(string $ref, array $onDisk): ?int
    {
        $repository = explode(':', $ref, 2)[0];
        $best = null;
        foreach ($onDisk as $have => $bytes) {
            if (explode(':', $have, 2)[0] === $repository && ($best === null || $bytes > $best)) {
                $best = $bytes;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function warmOne(System $system, array $item, bool $refresh = false): bool
    {
        $ref = (string) $item['ref'];

        try {
            if ($item['kind'] === HostPrewarmPlan::KIND_ACCOUNT) {
                $system->exec($this->accountImageCommand($system, $refresh), [], 2400);

                return true;
            }
            if ($item['kind'] === HostPrewarmPlan::KIND_BUILD) {
                $dockerfile = BuiltImage::dockerfile(
                    $ref,
                    is_array($item['extensions'] ?? null) ? $item['extensions'] : [],
                    is_array($item['packages'] ?? null) ? $item['packages'] : []
                );
                if ($dockerfile === null) {
                    return false;
                }
                $system->exec(
                    EngineFactory::default()->images()->hostBuildCommand($ref, $dockerfile, $refresh),
                    [],
                    2400
                );

                return true;
            }

            $system->exec(Privileged::docker()->pull($ref), [], 900);

            return true;
        } catch (\Exception $e) {
            $this->warn('  '.$e->getMessage());

            return false;
        }
    }

    private function accountImageCommand(System $system, bool $refresh): string
    {
        return $refresh
            ? AccountImage::refreshCommand()
            : AccountImage::ensureCommand($system->projectFilesTemplateDirPath('dind'));
    }

    /**
     * Give up current images we can rebuild, when the host is under its
     * reserve and only then.
     *
     * Everything {@see dropStaleBaseImages()} removes is obsolete and its
     * removal costs nothing. This removes images that are still perfectly
     * good, so it asks a harder question: the disk is short, these can all be
     * rebuilt from the catalogue, which do we least mind rebuilding?
     *
     * Least mind is the same ranking the warm plan spends by, and an image the
     * catalog does not rank at all -- a variant built on demand for one
     * account -- goes first. Dropping stops the moment the reserve is met, so
     * mild pressure gives up one variant rather than a whole PHP set.
     *
     * Only ever touches images the catalogue says we build. A pulled upstream
     * image is somebody else's to keep, and deleting it here would just make
     * the next deploy pull it again from a registry that still has it -- the
     * space is real but the trade is worse.
     *
     * @param  list<string>  $present
     * @param  list<string>  $runtimes
     * @return list<string> $present minus what was removed
     */
    private function reclaimUnderPressure(
        System $system,
        array $present,
        int $available,
        int $reserve,
        array $catalog
    ): array {
        if ($this->option('keep-unused') || $available >= $reserve) {
            return $present;
        }

        $drop = HostPrewarmPlan::reclaimableBuiltImages(
            $this->presentImageSizes($system, $present),
            $available,
            $reserve,
            $catalog
        );
        if ($drop === []) {
            $this->warn(sprintf(
                'Only %s free against a %s reserve, and nothing of ours is safe to drop.',
                HostPrewarmPlan::formatBytes($available),
                HostPrewarmPlan::formatBytes($reserve)
            ));

            return $present;
        }

        $this->warn(sprintf(
            'Only %s free against a %s reserve; giving up %d rebuildable image(s).',
            HostPrewarmPlan::formatBytes($available),
            HostPrewarmPlan::formatBytes($reserve),
            count($drop)
        ));

        return $this->removeImages($system, $present, $drop, 'reclaimed');
    }

    /**
     * What each present image costs on disk, keyed by ref.
     *
     * `docker images` prints human sizes and has no raw-byte format, so they
     * come back through the same parser the --budget option uses. A size that
     * will not parse is dropped rather than guessed at: an image of unknown
     * cost must not be chosen for deletion on the strength of a zero.
     *
     * @param  list<string>  $present
     * @return array<string, int>
     */
    private function presentImageSizes(System $system, array $present): array
    {
        $wanted = array_flip($present);
        try {
            $out = $system->exec(
                Privileged::docker()->imageNamesWithSizes(),
                [],
                60
            );
        } catch (\Exception $e) {
            return [];
        }

        $sizes = [];
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            $parts = explode("\t", trim($line), 2);
            if (count($parts) !== 2 || ! isset($wanted[$parts[0]])) {
                continue;
            }
            try {
                $bytes = HostPrewarmPlan::parseBytes(trim($parts[1]));
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            if ($bytes !== null) {
                $sizes[$parts[0]] = $bytes;
            }
        }

        return $sizes;
    }

    /**
     * @param  list<string>  $present
     * @param  list<string>  $refs
     * @return list<string>
     */
    private function removeImages(System $system, array $present, array $refs, string $verb): array
    {
        if ($this->option('dry-run')) {
            foreach ($refs as $ref) {
                $this->line("would have {$verb} base image {$ref}");
            }

            return $present;
        }

        $removed = [];
        foreach ($refs as $ref) {
            try {
                $system->exec(Privileged::docker()->forceRemoveImages($ref), [], 120);
                $this->line("{$verb} base image {$ref}");
                $removed[] = $ref;
            } catch (\Exception $e) {
                $this->warn("Could not remove {$ref}: ".$e->getMessage());
            }
        }

        return array_values(array_diff($present, $removed));
    }

    /**
     * Intermediate layers from the PHP base builds are dead weight once the
     * images exist — on a measured host that is ~1.5GB of the budget back.
     */
    private function pruneBuildCache(System $system): void
    {
        try {
            $system->exec(Privileged::docker()->pruneBuildCache(), [], 300);
        } catch (\Exception $e) {
            $this->warn('Could not prune the build cache: '.$e->getMessage());
        }
    }

    /**
     * Remove images we built that a current recipe would no longer produce,
     * before measuring the budget - they are dead weight and their space is
     * exactly what the new build needs.
     *
     * Every runtime the catalogue says the engine builds for, not just PHP:
     * Ruby's bases accumulate one per distinct apt package set and nothing
     * used to remove any of them.
     *
     * @param  list<string>  $present
     * @return list<string> $present minus what was removed
     */
    private function dropStaleBaseImages(System $system, array $present): array
    {
        $stale = HostPrewarmPlan::staleBuiltImages($present);
        if ($stale === []) {
            return $present;
        }

        if ($this->option('dry-run')) {
            foreach ($stale as $ref) {
                $this->line("would remove superseded base image {$ref}");
            }

            return $present;
        }

        foreach ($stale as $ref) {
            try {
                $system->exec(Privileged::docker()->forceRemoveImages($ref), [], 120);
                $this->line("removed superseded base image {$ref}");
            } catch (\Exception $e) {
                $this->warn("Could not remove {$ref}: ".$e->getMessage());
            }
        }

        return array_values(array_diff($present, $stale));
    }

    /**
     * Remove older tags of the account image. Never forced: a tag an account
     * container still runs on stays until that account moves to the new one.
     *
     * @param  list<string>  $present
     * @return list<string> $present minus what was removed
     */
    private function dropSupersededAccountImages(System $system, array $present): array
    {
        $removed = [];
        foreach (AccountImage::superseded($present) as $ref) {
            if ($this->option('dry-run')) {
                $this->line("would remove superseded account image {$ref}");

                continue;
            }
            try {
                $system->exec(Privileged::docker()->removeImages($ref), [], 120);
                $this->line("removed superseded account image {$ref}");
                $removed[] = $ref;
            } catch (\Exception $e) {
                $this->line("kept superseded account image {$ref}: an account still runs on it");
            }
        }

        return array_values(array_diff($present, $removed));
    }

    /**
     * @return list<string>
     */
    private function presentImages(System $system): array
    {
        try {
            $out = $system->exec(
                Privileged::docker()->imageNames(),
                [],
                60
            );
        } catch (\Exception $e) {
            return [];
        }

        $refs = [];
        foreach (preg_split('/\r?\n/', $out) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_ends_with($line, ':<none>')) {
                $refs[] = $line;
            }
        }

        return $refs;
    }

    /** Free space where the host keeps its images, else under core's own /. */
    private function availableBytes(System $system): ?int
    {
        foreach ([Privileged::probes()->diskFreeInKilobytes('/var/lib/docker'), ['df', '-Pk', '/']] as $command) {
            try {
                $out = $system->exec($command, [], 60);
            } catch (\Exception $e) {
                continue;
            }

            $lines = preg_split('/\r?\n/', trim($out)) ?: [];
            if (count($lines) < 2) {
                continue;
            }
            $fields = preg_split('/\s+/', trim($lines[count($lines) - 1])) ?: [];
            if (isset($fields[3]) && ctype_digit($fields[3])) {
                return ((int) $fields[3]) * 1024;
            }
        }

        return null;
    }

    /**
     * @param  array{selected: list<array<string, mixed>>, skipped: list<array<string, mixed>>}  $plan
     */
    private function renderPlan(array $plan): void
    {
        $rows = [];
        foreach ($plan['selected'] as $item) {
            $rows[] = $this->planRow('warm', $item);
        }
        foreach ($plan['skipped'] as $item) {
            $rows[] = $this->planRow((string) ($item['reason'] ?? 'skip'), $item);
        }

        $this->table(['', 'Image', 'Kind', 'Priority', 'Download', 'Why'], $rows);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    private function planRow(string $verdict, array $item): array
    {
        $bytes = $item['bytes'] ?? null;

        return [
            $verdict,
            (string) $item['ref'],
            (string) $item['kind'],
            (string) ($item['prewarm'] ?? ''),
            HostPrewarmPlan::formatBytes(is_int($bytes) ? $bytes : null),
            (string) $item['why'],
        ];
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
