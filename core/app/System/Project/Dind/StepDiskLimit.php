<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\CacheManager\HostPrewarmPlan;
use App\Lib\Limits\ResourceLimit;
use App\System;
use App\System\Privileged;
use App\System\Project\Dind as DindProject;

/**
 * Disk checked while a deploy step runs, not only before it (one pull took a host from 34 GB free to 0):
 * the account's inner Docker store lands on the host as uid 0, so user quota never counts it.
 */
final class StepDiskLimit
{
    public function __construct(
        private readonly System $system,
        private readonly ?int $hostMinimumBytes,
        private readonly string $homeDir,
        private readonly ?int $limitMb,
    ) {}

    /** Null when neither limit applies, so the step is not probed at all. */
    public static function for(DindProject $project): ?self
    {
        $minimum = HostDiskGuard::minimumFrom(config('deploy.host_min_free'));
        $limit = $project->userModel()->getDiskSpaceLimit();
        if ($minimum === null && ($limit === null || ResourceLimit::isUnlimited($limit))) {
            return null;
        }

        return new self($project->system(), $minimum, $project->homeDirPath(), $limit);
    }

    /** What was exceeded, or null to carry on. A reading that cannot be taken carries on. */
    public function reason(): ?string
    {
        return $this->hostShortfall() ?? $this->limitExcess();
    }

    private function hostShortfall(): ?string
    {
        if ($this->hostMinimumBytes === null) {
            return null;
        }
        $lowest = (new HostDiskGuard($this->system, $this->hostMinimumBytes))->lowest();
        if ($lowest === null || $lowest['free'] >= $this->hostMinimumBytes) {
            return null;
        }

        return $this->underMinimum($lowest['free'], $lowest['path']);
    }

    /**
     * The same defect {@see overLimit()} fixes on the project's limit: a host 50 MB under a 3G minimum prints
     * its free space as `3G` too, so "has 3G free on /var/lib/docker, under DEPLOY_HOST_MIN_FREE (3G)" reads as
     * a host with room. The figure is shown finer until it reads as less than the minimum, and dropped when even
     * a thousandth of a GB would repeat it.
     */
    private function underMinimum(int $free, string $path): string
    {
        $minimumText = HostPrewarmPlan::formatBytes($this->hostMinimumBytes);
        $freeText = HostPrewarmPlan::formatBytes($free);
        if ($freeText !== $minimumText) {
            return "the engine host has {$freeText} free on {$path}, under DEPLOY_HOST_MIN_FREE ({$minimumText})";
        }
        foreach ([2, 3] as $decimals) {
            $freeText = HostPrewarmPlan::formatBytes($free, $decimals);
            if ($freeText !== $minimumText) {
                return "the engine host has {$freeText} free on {$path}, under DEPLOY_HOST_MIN_FREE ({$minimumText})";
            }
        }

        return "the engine host has less than {$minimumText} free on {$path} (DEPLOY_HOST_MIN_FREE)";
    }

    private function limitExcess(): ?string
    {
        if ($this->limitMb !== null && ! ResourceLimit::isUnlimited($this->limitMb)) {
            $used = $this->usedBytes();
            $limit = $this->limitMb * 1024 * 1024;
            if ($used !== null && $used > $limit) {
                return $this->overLimit($used, $limit);
            }
        }

        return null;
    }

    /**
     * Stopping a build a few MB over its limit is real (the image export was still growing), but a tenth of a GB
     * rounds both figures to the same number: "uses 20G, over its 20G disk limit". Both are then shown finer, until
     * the one over reads as more than the limit, and the sentence drops the figure when even a thousandth would not.
     */
    private function overLimit(int $used, int $limit): string
    {
        $usedText = HostPrewarmPlan::formatBytes($used);
        $limitText = HostPrewarmPlan::formatBytes($limit);
        if ($usedText !== $limitText) {
            return "the project uses {$usedText}, over its {$limitText} disk limit";
        }
        foreach ([2, 3] as $decimals) {
            $usedText = HostPrewarmPlan::formatBytes($used, $decimals);
            $limitText = HostPrewarmPlan::formatBytes($limit, $decimals);
            if ($usedText !== $limitText) {
                return "the project uses {$usedText}, over its {$limitText} disk limit";
            }
        }

        return "the project is over its {$limitText} disk limit";
    }

    /** The whole home, the inner Docker store under it included. */
    private function usedBytes(): ?int
    {
        try {
            $output = $this->system->execOnHost(Privileged::probes()->diskUsageInKilobytes($this->homeDir));
        } catch (\Throwable) {
            return null;
        }
        $kb = preg_split('/\s+/', trim($output))[0] ?? '';

        return ctype_digit($kb) ? (int) $kb * 1024 : null;
    }
}
