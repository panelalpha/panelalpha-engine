<?php

namespace App\System\Project;

use App\Lib\Limits\ResourceLimit;
use App\Models\User;
use App\System;

/**
 * The account container's resource limits as the compose templates take them.
 * An unset or unlimited limit is left out, so it never reaches Docker as a value.
 */
final class ContainerLimits
{
    public const PIDS_MIN = 256;

    public const PIDS_MAX = 1024;

    /**
     * @return array{cpu_limit: string, memory_limit: string, pids_limit: int, device_read_bps: int|null, device_write_bps: int|null, block_device: string}
     */
    public static function templateVars(User $user, System $system): array
    {
        $deviceReadBps = self::enforcedInt($user->getDeviceReadBps());
        $deviceWriteBps = self::enforcedInt($user->getDeviceWriteBps());
        $memoryMb = $user->effectiveMemoryLimit();

        return [
            'cpu_limit' => (string) ResourceLimit::enforced($user->getCpuLimit()),
            'memory_limit' => (string) $memoryMb,
            'pids_limit' => self::pidsLimit($memoryMb),
            'device_read_bps' => $deviceReadBps,
            'device_write_bps' => $deviceWriteBps,
            'block_device' => $deviceReadBps !== null || $deviceWriteBps !== null
                ? $system->filesystem()->getHomeFilesystemParentBlockDevice()
                : '',
        ];
    }

    /**
     * A PHP hosting account's process cap. Half a process per MB of its memory limit runs out before its memory does
     * (a shell holds well under 1 MB), so a fork bomb stops at this cap instead of filling the memory and having the
     * OOM killer take php-fpm and the webserver in a loop that only a rebuild ends. Without it the account gets
     * systemd's per-container default, which grows with the host's RAM.
     */
    public static function pidsLimit(int $memoryMb): int
    {
        return max(self::PIDS_MIN, min(self::PIDS_MAX, intdiv($memoryMb, 2)));
    }

    private static function enforcedInt(?int $value): ?int
    {
        $enforced = ResourceLimit::enforced($value);

        return $enforced === null ? null : (int) $enforced;
    }
}
