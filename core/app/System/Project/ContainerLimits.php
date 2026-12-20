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

    /** The app's services are capped from the account's limit when they are deployed. */
    public const APP_MEMORY_AT_NEXT_REBUILD = 'The memory limit is on the account at once, but the app\'s containers '
        .'inside it keep the caps they were deployed with until the project is next rebuilt: rebuild the project to '
        .'apply it to them.';

    /**
     * Docker cannot change a running container's device limits, and a container project's rebuild keeps its account
     * container: recreating it would restart the account's own dockerd and every app in it.
     */
    public const DEVICE_LIMITS_KEPT_BY_CONTAINER_PROJECT = 'The disk read and write limits are saved, but a container '
        .'project keeps its current ones: Docker cannot change them on a running container, and a rebuild redeploys the '
        .'app without recreating the account container that holds it, so they apply only when that container is created again.';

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

    /** Half a process per MB of memory, so a fork bomb stops at the cap before the OOM killer takes php-fpm. */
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
