<?php

namespace App\Lib\Host;

/**
 * The CPU limits Docker takes for a container: 0.01 up to the host's CPU count. -1 and 0 mean no limit.
 */
final class HostCpus
{
    public const MIN = 0.01;

    private static ?int $fake = null;

    /** The host's CPU count from /proc/cpuinfo, which is not namespaced; null when it cannot be read. */
    public static function count(): ?int
    {
        if (self::$fake !== null) {
            return self::$fake;
        }
        $raw = is_readable('/proc/cpuinfo') ? (string) @file_get_contents('/proc/cpuinfo') : '';
        $cpus = preg_match_all('/^processor\s*:/m', $raw);

        return $cpus > 0 ? $cpus : null;
    }

    public static function fake(?int $cpus): void
    {
        self::$fake = $cpus;
    }

    /** Why Docker would refuse $cpus as a limit; null when it takes it, or when the host's count is unknown. */
    public static function problem(float $cpus, ?int $hostCpus): ?string
    {
        if ($cpus <= 0) {
            return null;
        }
        if ($cpus < self::MIN) {
            return 'The CPU limit must be -1 for unlimited, or at least '.self::MIN.'.';
        }
        if ($hostCpus !== null && $cpus > $hostCpus) {
            return "The CPU limit must be -1 for unlimited, or at most {$hostCpus}, the CPUs this server has.";
        }

        return null;
    }
}
