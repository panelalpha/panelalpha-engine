<?php

namespace App\Lib\Deploy\Inspect\Report;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;

/**
 * What the application needs from its project, as its app config declares it: the recipe's own measurement, never a
 * figure added up from compose limits, which cap services under one account cgroup and say nothing about what they use.
 */
final class ResourcesReport
{
    /**
     * `memory_mb` is the smallest project `memory_limit` the application is known to run on; `declared_in` names the app
     * config that says so. Both are null when nothing declares it.
     *
     * @return array{memory_mb: ?int, declared_in: ?string}
     */
    public static function of(?AppConfig $appConfig, ?string $origin): array
    {
        $memoryMb = $appConfig?->resources()?->memoryMb;

        return [
            'memory_mb' => $memoryMb,
            'declared_in' => $memoryMb === null ? null : $origin,
        ];
    }
}
