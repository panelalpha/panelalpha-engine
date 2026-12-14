<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Puts a project's disk, inode, memory and CPU limits on its account one change at a time, as the database holds them
 * when the change runs: overlapping requests each hold the values they read, and a rebuild holds the ones it started
 * with, so applying those can leave the account on a limit the project no longer stores.
 */
final class StoredLimits
{
    public const array KEYS = ['disk_space_limit', 'inodes_limit', 'memory_limit', 'cpu_limit'];

    public const array QUOTA_KEYS = ['disk_space_limit', 'inodes_limit'];

    /** How long a lock lives if its holder dies; longer than a setquota or a docker update. */
    public const int SECONDS = 60;

    /** How long a change waits for the one before it; tests shorten it with config `limits.apply_lock_wait_seconds`. */
    public const int WAIT_SECONDS = 30;

    /**
     * Runs $apply with $user's limits read again from the database, while no other apply of the project runs.
     * $apply is given the limits whose stored value differs from the one $user held.
     *
     * @template T
     *
     * @param  callable(list<string>): T  $apply
     * @return T
     *
     * @throws ProblemException 409 `limits_busy` when another apply holds the project past {@see WAIT_SECONDS}
     */
    public static function apply(User $user, callable $apply): mixed
    {
        $wait = (int) config('limits.apply_lock_wait_seconds', self::WAIT_SECONDS);

        try {
            return Cache::lock(self::key($user->username), self::SECONDS)
                ->block($wait, static fn (): mixed => $apply(self::reload($user)));
        } catch (LockTimeoutException) {
            throw ProblemException::conflict(
                'limits',
                'limits_busy',
                "The limits of project '{$user->username}' are saved, but another change of them is still being "
                .'applied; send the same request again.',
            );
        }
    }

    /**
     * Copies the stored limits into $user, leaving its other details as they are.
     *
     * @return list<string> the limits that changed
     */
    public static function reload(User $user): array
    {
        if (! $user->exists) {
            return [];
        }
        $stored = User::query()->whereKey($user->getKey())->first()?->getDetails();
        if ($stored === null) {
            return [];
        }

        $held = $user->getDetails();
        $changed = [];
        foreach (self::KEYS as $key) {
            if (($held[$key] ?? null) !== ($stored[$key] ?? null)) {
                $changed[$key] = $stored[$key] ?? null;
            }
        }
        if ($changed !== []) {
            $user->setDetails($changed);
        }

        return array_keys($changed);
    }

    public static function key(string $username): string
    {
        return 'project-limits:'.strtolower($username);
    }
}
