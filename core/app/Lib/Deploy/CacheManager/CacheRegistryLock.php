<?php

namespace App\Lib\Deploy\CacheManager;

use App\Lib\Deploy\Dind\DindImageStore;

/**
 * The exclusive side of {@see DindImageStore::PUSH_LOCK}: deleting tags and
 * garbage-collecting while no push is uploading layers a GC would delete.
 */
final class CacheRegistryLock
{
    /** How long a caller waits for the pushes to let go before it gives up. */
    public const WAIT_SECONDS = 300;

    /**
     * Run $work holding the lock exclusively. False when the lock could not be
     * taken within $waitSeconds, in which case $work did not run: a waiting
     * exclusive flock does not stop new shared ones, so overlapping pushes
     * would otherwise keep it waiting for ever.
     *
     * @param  callable(): void  $work
     */
    public static function exclusive(callable $work, int $waitSeconds = self::WAIT_SECONDS): bool
    {
        $path = DindImageStore::pushLock();
        if (! file_exists($path)) {
            @touch($path);
        }
        $lock = @fopen($path, 'r');
        if ($lock === false) {
            return false;
        }
        if (! self::acquire($lock, $waitSeconds)) {
            fclose($lock);

            return false;
        }

        try {
            $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return true;
    }

    /** @param resource $lock */
    private static function acquire($lock, int $waitSeconds): bool
    {
        $deadline = microtime(true) + max(0, $waitSeconds);
        while (! flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(200_000);
        }

        return true;
    }
}
