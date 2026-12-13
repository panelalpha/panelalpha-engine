<?php

namespace App\Lib\Task;

use Illuminate\Support\Facades\Log;

/**
 * Caps concurrent log streams, task and container alike, in one bound: each holds one of core's php-fpm workers for as
 * long as it follows, and core's pool has no request timeout, so without the bound followers could take every worker
 * and leave the API, the panel and the password gate none. A slot is a flock()ed file, which the kernel frees when a
 * killed worker cannot.
 */
final class LogStreamLimiter
{
    /** A quarter of core's 16 php-fpm workers (config/core/php-fpm-pool.conf), so streams never take most of the pool. */
    public const MAX_CONCURRENT = 4;

    /**
     * How long one stream holds its slot and its worker: a task can run for hours, so its follower opens the next
     * stream where this one stopped.
     */
    public const MAX_SECONDS = 600;

    public const CODE = 'task_log_streams_busy';

    public const MESSAGE = 'Too many log streams are open: task and container log streams share '.self::MAX_CONCURRENT.' slots. '
        .'Close one and retry, or read the task\'s log a page at a time instead.';

    public const CONTAINER_CODE = 'container_log_streams_busy';

    public const CONTAINER_MESSAGE = 'Too many log streams are open: task and container log streams share '.self::MAX_CONCURRENT.' slots. '
        .'Close one and retry in a few seconds, or read the service\'s log once, without following it, instead.';

    public static function directory(): string
    {
        return storage_path('framework/task-log-streams');
    }

    /**
     * A free slot, held until release(), or null when every one is in use. When the
     * directory cannot be created nothing can be counted, so nothing is refused either.
     *
     * @return resource|null
     */
    public static function acquire(int $limit = self::MAX_CONCURRENT)
    {
        $dir = self::directory();

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            Log::warning('Could not create the task log stream limiter directory', ['path' => $dir]);

            return fopen('php://memory', 'r+') ?: null;
        }

        for ($slot = 0; $slot < $limit; $slot++) {
            $handle = self::openSlot($dir, $slot);
            if ($handle === null) {
                continue;
            }

            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }

            fclose($handle);
        }

        return null;
    }

    /**
     * @param  resource|null  $handle
     */
    public static function release($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /** How many slots are in use right now. */
    public static function active(int $limit = self::MAX_CONCURRENT): int
    {
        $dir = self::directory();
        if (! is_dir($dir)) {
            return 0;
        }

        $used = 0;
        for ($slot = 0; $slot < $limit; $slot++) {
            $handle = self::openSlot($dir, $slot);
            if ($handle === null) {
                continue;
            }

            if (self::isHeld($handle)) {
                $used++;
            }

            fclose($handle);
        }

        return $used;
    }

    /** @return resource|null */
    private static function openSlot(string $dir, int $slot)
    {
        $handle = @fopen($dir.'/slot-'.$slot, 'c');

        return $handle === false ? null : $handle;
    }

    /**
     * Whether another process holds the slot; a free one is locked and released again to tell.
     *
     * @param  resource  $handle
     */
    private static function isHeld($handle): bool
    {
        if (! @flock($handle, LOCK_EX | LOCK_NB)) {
            return true;
        }
        @flock($handle, LOCK_UN);

        return false;
    }
}
