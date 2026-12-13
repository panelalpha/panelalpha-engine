<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One change of a project's site protection at a time: every change rewrites the vhosts from the state it loaded,
 * so each takes the project's lock, reloads the project and works on what the change before it stored.
 *
 * The wait is short on purpose: the panel gives an ordinary Engine call 30 seconds, and a change applied after its
 * caller gave up would be stored twice on retry. A change that cannot start in time is refused with 409.
 */
final class SiteProtectionLock
{
    /** How long the lock lives if its holder dies; longer than the vhost rebuild it guards. */
    public const int LOCK_SECONDS = 120;

    /**
     * How long a change waits for the one before it: with a vhost rebuild of about ten seconds after it, the call
     * still answers inside the panel's 30. Tests shorten it with config `site_protection.lock_wait_seconds`.
     */
    public const int WAIT_SECONDS = 15;

    public static function key(User $user): string
    {
        return 'site-protection:'.strtolower((string) $user->username);
    }

    /**
     * Runs `$change` holding the project's lock, on the project as last stored.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws ProblemException 409 `$code` when the change before it still runs after {@see WAIT_SECONDS}
     */
    public static function run(User $user, string $field, string $code, string $busy, callable $change): mixed
    {
        $wait = (int) config('site_protection.lock_wait_seconds', self::WAIT_SECONDS);

        try {
            return Cache::lock(self::key($user), self::LOCK_SECONDS)->block($wait, static function () use ($user, $change): mixed {
                if ($user->exists) {
                    $user->refresh();
                }

                return $change();
            });
        } catch (LockTimeoutException) {
            throw ProblemException::conflict($field, $code, $busy);
        }
    }
}
