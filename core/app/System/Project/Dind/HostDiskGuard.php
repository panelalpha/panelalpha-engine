<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\CacheManager\HostPrewarmPlan;
use App\System;
use App\System\Privileged;
use App\System\Project\Dind;

/**
 * Refuse a deploy up front when the engine host is nearly out of disk, not as ENOSPC blamed on the account deploying.
 * Checked where a deploy writes: the host's Docker root (base images, host builds) and /home (every inner Docker).
 */
final class HostDiskGuard
{
    /** Roughly one real PHP deploy (a Matomo account measured 2.1G) plus margin. */
    public const DEFAULT_MINIMUM = '3G';

    /** Where the host keeps images, build cache and the cache registry's volume. */
    public const DOCKER_ROOT = '/var/lib/docker';

    public const PATHS = [self::DOCKER_ROOT, '/home'];

    public function __construct(
        private readonly System $system,
        private readonly ?int $minimumBytes,
    ) {}

    /**
     * DEPLOY_HOST_MIN_FREE as bytes, or null when the check is off. Empty means the default; an unparseable
     * value falls back to it rather than blocking every deploy.
     */
    public static function minimumFrom(mixed $configured): ?int
    {
        $value = is_scalar($configured) ? strtolower(trim((string) $configured)) : '';
        if (in_array($value, ['0', 'off', 'none', 'false'], true)) {
            return null;
        }
        try {
            $bytes = HostPrewarmPlan::parseBytes($value === '' ? self::DEFAULT_MINIMUM : $value);
        } catch (\InvalidArgumentException $e) {
            $bytes = HostPrewarmPlan::parseBytes(self::DEFAULT_MINIMUM);
        }

        return $bytes !== null && $bytes > 0 ? $bytes : null;
    }

    /**
     * What to fail the deploy with, or null to go ahead. A free-space
     * reading that cannot be taken is not a reason to refuse.
     */
    public function refusal(): ?HostDiskLowException
    {
        if ($this->minimumBytes === null) {
            return null;
        }

        $lowest = $this->lowest();
        if ($lowest === null || $lowest['free'] >= $this->minimumBytes) {
            return null;
        }

        return new HostDiskLowException(sprintf(
            'Deploy refused before it started: the engine host has %s free on %s, below the %s '
            .'a deploy needs (DEPLOY_HOST_MIN_FREE). Free disk on the host and deploy again; '
            .'pruning the base images no project has used recently frees the most.',
            HostPrewarmPlan::formatBytes($lowest['free']),
            $lowest['path'],
            HostPrewarmPlan::formatBytes($this->minimumBytes)
        ), $lowest['path']);
    }

    /**
     * The refusal, after first freeing what no running application needs: the host's build cache when its Docker root
     * is short, then the container projects' build caches (down to DEPLOY_PROJECT_BUILD_CACHE_MAX, then whole), with
     * $deploying's own last. Null when enough is free by then.
     *
     * @param  ?list<Dind>  $projects  the projects to prune, or null for every one there is
     * @param  callable(string): void  $report
     */
    public function refusalAfterReclaim(?Dind $deploying, callable $report, ?array $projects = null): ?HostDiskLowException
    {
        $refusal = $this->refusal();
        if ($refusal === null || $this->minimumBytes === null) {
            return $refusal;
        }

        $minimum = $this->minimumBytes;
        $lowest = $this->lowest();
        $report(sprintf(
            'The engine host has %s free on %s, below the %s a deploy needs; pruning build caches first.',
            HostPrewarmPlan::formatBytes($lowest['free'] ?? null),
            $refusal->path,
            HostPrewarmPlan::formatBytes($minimum),
        ));
        $enough = function () use ($minimum): bool {
            $lowest = $this->lowest();

            return $lowest === null || $lowest['free'] >= $minimum;
        };

        $docker = $this->usage(self::DOCKER_ROOT);
        if ($docker !== null && $docker['free'] < $minimum) {
            try {
                $this->system->exec(Privileged::docker()->pruneBuildCacheUntilFree($minimum), [], 300);
            } catch (\Throwable $e) {
                $report('Could not prune the host build cache: '.trim($e->getMessage()));
            }
        }
        if (! $enough()) {
            try {
                $projects ??= ProjectBuildCaches::projects($deploying);
            } catch (\Throwable $e) {
                $report('Could not list the container projects: '.trim($e->getMessage()));
                $projects = [];
            }
            $freed = ProjectBuildCaches::reclaim($projects, ProjectBuildCaches::configuredCap(), $enough, $report);
            if ($freed > 0) {
                $report('Pruned '.HostPrewarmPlan::formatBytes($freed).' of container projects\' build cache.');
            }
        }

        return $this->refusal();
    }

    /**
     * The deploy path with the least free space, or null when none could be read.
     *
     * @return array{path: string, free: int, size: int}|null
     */
    public function lowest(): ?array
    {
        $lowest = null;
        foreach (self::PATHS as $path) {
            $usage = $this->usage($path);
            if ($usage !== null && ($lowest === null || $usage['free'] < $lowest['free'])) {
                $lowest = ['path' => $path] + $usage;
            }
        }

        return $lowest;
    }

    /** @return array{free: int, size: int}|null */
    public function usage(string $path): ?array
    {
        try {
            $output = $this->system->execOnHost(Privileged::probes()->diskFreeInKilobytes($path));
        } catch (\Throwable $e) {
            if (Privileged::hostNamespacesUnavailable($e->getMessage())) {
                throw $e;
            }

            return null;
        }

        $lines = array_values(array_filter(preg_split('/\r?\n/', trim($output)) ?: []));
        if (count($lines) < 2) {
            return null;
        }
        $fields = preg_split('/\s+/', trim($lines[count($lines) - 1])) ?: [];
        if (! isset($fields[1], $fields[3]) || ! ctype_digit($fields[1]) || ! ctype_digit($fields[3])) {
            return null;
        }

        return ['free' => (int) $fields[3] * 1024, 'size' => (int) $fields[1] * 1024];
    }
}
