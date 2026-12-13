<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One change of a project's own php.ini directives at a time: a change reads and writes back the version's whole
 * file, so concurrent changes would drop each other's directives.
 */
final class CustomIniLock
{
    /** How long a lock lives if its holder dies; longer than a write and the PHP restart after it. */
    public const int SECONDS = 120;

    /** How long a change waits for the one before it; tests shorten it with config `php.custom_ini_lock_wait_seconds`. */
    public const int WAIT_SECONDS = 60;

    /**
     * Runs $work while no other change of $username's php.ini directives runs. A change still waiting after
     * {@see WAIT_SECONDS} is answered 409 `php_ini_busy`.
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
        $wait = (int) config('php.custom_ini_lock_wait_seconds', self::WAIT_SECONDS);

        try {
            return Cache::lock(self::key($username), self::SECONDS)->block($wait, $work);
        } catch (LockTimeoutException) {
            throw ProblemException::conflict(
                'settings',
                'php_ini_busy',
                "Another change of project '{$username}''s php.ini directives is still being written; try again.",
            );
        }
    }

    public static function key(string $username): string
    {
        return 'php-custom-ini:'.strtolower($username);
    }
}
