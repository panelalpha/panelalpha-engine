<?php

namespace App\System\Project\PhpHosting\WordPress;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One maintenance mode change of a WordPress install at a time. A change runs WP-CLI, then reads the mode back to tell
 * a refusal from the state it asked for; two at once each read the other's state.
 *
 * The wait stays inside the panel's 30 seconds for an Engine call; a change that cannot start in time is answered 409
 * and changes nothing.
 */
final class MaintenanceLock
{
    /** How long the lock lives if its holder dies; longer than a change's few WP-CLI runs. */
    public const int LOCK_SECONDS = 120;

    /** Tests shorten it with config `wordpress.maintenance_lock_wait_seconds`. */
    public const int WAIT_SECONDS = 20;

    public function __construct(
        private string $install,
    ) {}

    public static function key(string $install): string
    {
        return 'wp-maintenance:'.$install;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws Exception 409 when the change before it still runs after {@see WAIT_SECONDS}
     */
    public function run(callable $change): mixed
    {
        $wait = (int) config('wordpress.maintenance_lock_wait_seconds', self::WAIT_SECONDS);

        try {
            return Cache::lock(self::key($this->install), self::LOCK_SECONDS)->block($wait, $change);
        } catch (LockTimeoutException) {
            throw new Exception('Another maintenance mode change of this WordPress is still running; nothing was changed. Try again once it has finished.', 409);
        }
    }
}
