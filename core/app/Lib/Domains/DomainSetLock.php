<?php

namespace App\Lib\Domains;

use App\Exceptions\ProblemException;
use App\Lib\Limits\CreateLock;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * One change at a time to which domains a project has and which of them is its main one: a delete, a subdomain's
 * insert with its parent check, a main-domain switch or rename, and a PHP version change. A delete removes the vhost before the row, which takes
 * seconds, and a subdomain or switch made in that window would point at a deleted domain. Each holder reads what it
 * checks again once it holds the lock.
 */
final class DomainSetLock
{
    /** How long the lock lives if its holder dies; longer than a delete's host teardown. */
    public const int SECONDS = 300;

    public const string CODE = 'domain_change_running';

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @param  int  $seconds  how long the lock lives if its holder dies; a main domain rename outlasts a delete
     * @return T
     *
     * @throws ProblemException 409 domain_change_running when the change before this one does not finish in time
     * @throws \RuntimeException what $work throws, as it threw it
     */
    public static function hold(User $user, callable $work, int $seconds = self::SECONDS): mixed
    {
        $wait = (int) config('limits.create_lock_wait_seconds', CreateLock::WAIT_SECONDS);

        try {
            return Cache::lock(self::key($user), $seconds)->block($wait, $work);
        } catch (LockTimeoutException) {
            throw ProblemException::conflict('domain', self::CODE, 'Another change to this project\'s domains is still running; try again.');
        }
    }

    public static function key(User $user): string
    {
        return "project-domains:{$user->id}";
    }
}
