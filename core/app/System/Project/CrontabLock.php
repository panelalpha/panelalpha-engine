<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One change of a project's crontab at a time.
 *
 * A create, update or delete reads and writes back the whole crontab, so concurrent changes would drop each other's
 * jobs.
 */
final class CrontabLock
{
    /** How long a lock lives if its holder dies; longer than any crontab change holding it. */
    public const int SECONDS = 60;

    /** How long a change waits for the one before it; tests shorten it with config `cron.crontab_lock_wait_seconds`. */
    public const int WAIT_SECONDS = 30;

    /**
     * Runs $work while no other change of $username's crontab runs. A change still waiting after
     * {@see WAIT_SECONDS} is answered 409 `crontab_busy`.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ProblemException
     */
    public static function hold(string $username, callable $work): mixed
    {
        $wait = (int) config('cron.crontab_lock_wait_seconds', self::WAIT_SECONDS);

        try {
            return Cache::lock(self::key($username), self::SECONDS)->block($wait, $work);
        } catch (LockTimeoutException) {
            throw ProblemException::conflict(
                'cron',
                'crontab_busy',
                "Another change of project '{$username}''s cron jobs is still being written; try again.",
            );
        }
    }

    public static function key(string $username): string
    {
        return 'crontab:'.strtolower($username);
    }
}
