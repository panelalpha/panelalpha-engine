<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\CacheManager\HostPrewarmPlan;
use App\Models\User;
use App\System\Project\Dind;

/**
 * Every container project builds in its own Docker, whose BuildKit cache lives under /home and is never pruned while
 * the project exists: twenty projects held ~30 GB of it on a 60 GB server, and the next deploy was refused for disk.
 * A running application never reads its build cache; only the next build of the same project does, and that build
 * reuses the most recently used layers. So after a deploy each project keeps up to DEPLOY_PROJECT_BUILD_CACHE_MAX of
 * it, and when the server runs low the caches go: first down to that size, then whole.
 */
final class ProjectBuildCaches
{
    /** Room for one build's layers of a typical stack; what a redeploy reuses first is kept. */
    public const DEFAULT_CAP = '2G';

    private const TRIM_SECONDS = 120;

    private const PRUNE_SECONDS = 300;

    /** DEPLOY_PROJECT_BUILD_CACHE_MAX as bytes, or null when it is off; an unreadable value falls back to the default. */
    public static function capFrom(mixed $configured): ?int
    {
        $value = is_scalar($configured) ? strtolower(trim((string) $configured)) : '';
        if (in_array($value, ['0', 'off', 'none', 'false'], true)) {
            return null;
        }
        try {
            $bytes = HostPrewarmPlan::parseBytes($value === '' ? self::DEFAULT_CAP : $value);
        } catch (\InvalidArgumentException) {
            $bytes = HostPrewarmPlan::parseBytes(self::DEFAULT_CAP);
        }

        return $bytes !== null && $bytes > 0 ? $bytes : null;
    }

    public static function configuredCap(): ?int
    {
        return self::capFrom(config('deploy.project_build_cache_max'));
    }

    /**
     * Once a deploy serves: the project's build cache down to the cap, the least recently used first. Best effort, so a
     * daemon that does not answer leaves the deploy as it was.
     */
    public static function trimAfterDeploy(Dind $dind, ?int $cap): void
    {
        if ($cap === null) {
            return;
        }
        $logger = $dind->shell()->logger();
        try {
            $freed = $dind->accountDaemon()->pruneBuildCacheAbove($cap, self::TRIM_SECONDS);
        } catch (\Throwable $e) {
            $logger?->warn('Could not trim the build cache: '.trim($e->getMessage()));

            return;
        }
        if ($freed > 0) {
            $logger?->info('Build cache trimmed to '.HostPrewarmPlan::formatBytes($cap).' for the next deploy: '
                .HostPrewarmPlan::formatBytes($freed).' freed.');
        }
    }

    /**
     * Frees disk from the projects' build caches until $enough() says so: every project down to the cap first, then
     * every project's whole cache. A project whose daemon does not answer is passed over.
     *
     * @param  iterable<Dind>  $projects
     * @param  callable(): bool  $enough
     * @param  callable(string): void  $report
     * @return int the bytes freed
     */
    public static function reclaim(iterable $projects, ?int $cap, callable $enough, callable $report): int
    {
        $projects = is_array($projects) ? $projects : iterator_to_array($projects, false);
        $freed = 0;
        foreach ($cap === null ? [0] : [$cap, 0] as $keep) {
            foreach ($projects as $dind) {
                if ($enough()) {
                    return $freed;
                }
                try {
                    $daemon = $dind->accountDaemon();
                    $freed += $keep === 0
                        ? $daemon->pruneBuildCache(self::PRUNE_SECONDS)
                        : $daemon->pruneBuildCacheAbove($keep, self::PRUNE_SECONDS);
                } catch (\Throwable $e) {
                    $report("Could not prune the build cache of '{$dind->username()}': ".trim($e->getMessage()));
                }
            }
        }

        return $freed;
    }

    /**
     * Every container project there is, $last at the end: the deploy that asks keeps its own cache the longest.
     *
     * @return list<Dind>
     */
    public static function projects(?Dind $last = null): array
    {
        $projects = [];
        $own = null;
        foreach (User::all() as $user) {
            $runtime = $user->project()->runtime();
            if (! $runtime instanceof Dind || ! $runtime->exists()) {
                continue;
            }
            if ($last !== null && $runtime->username() === $last->username()) {
                $own = $runtime;

                continue;
            }
            $projects[] = $runtime;
        }

        return $own === null ? $projects : [...$projects, $own];
    }
}
