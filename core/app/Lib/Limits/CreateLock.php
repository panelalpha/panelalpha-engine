<?php

namespace App\Lib\Limits;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * One create of a counted resource (domains, databases, FTP and SFTP accounts) of a project at a time.
 *
 * A limit is checked by counting the project's rows and then adding one; without this lock two creates sent together
 * both pass and leave the project over its limit.
 */
final class CreateLock
{
    /** How long a lock lives if its holder dies; longer than any create holding it. */
    public const int SECONDS = 120;

    /** How long a create waits for the one before it; tests shorten it with config `limits.create_lock_wait_seconds`. */
    public const int WAIT_SECONDS = 60;

    /**
     * Runs $work while no other create of $kind runs for the project. A create still waiting after
     * {@see WAIT_SECONDS} is answered 409 `create_in_progress`.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function hold(User $user, string $kind, callable $work): mixed
    {
        try {
            return self::block($user, $kind, $work);
        } catch (LockTimeoutException) {
            abort(new JsonResponse([
                'message' => 'Another create of the same kind is still running for this project; try again.',
                'error_type' => 'create_in_progress',
            ], 409));
        }
    }

    /**
     * {@see hold()} for a caller that answers the timeout itself.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws LockTimeoutException
     */
    public static function block(User $user, string $kind, callable $work): mixed
    {
        $wait = (int) config('limits.create_lock_wait_seconds', self::WAIT_SECONDS);

        return Cache::lock(self::key($user, $kind), self::SECONDS)->block($wait, $work);
    }

    public static function key(User $user, string $kind): string
    {
        return "project-create:{$user->id}:{$kind}";
    }
}
