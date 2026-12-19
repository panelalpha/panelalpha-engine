<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The file manager writes running in a project, so a suspend saves the project as suspended only once none runs: the
 * status was read when a write started, and an unzip or a copy kept writing for seconds after the save. A write that
 * starts while a suspend waits for the others is refused, as one after the save is.
 */
final class ProjectFileWrites
{
    /** How long an entry outlives a request that died without ending it. */
    public const ENTRY_SECONDS = 900;

    /** How long a suspend waits for the running writes. Tests shorten it with config `projects.file_writes_wait_seconds`. */
    public const WAIT_SECONDS = 20;

    private const POLL_MICROSECONDS = 100_000;

    private const MUTEX_SECONDS = 10;

    /** @var array<string, true> the entries this process began and has not ended */
    private static array $open = [];

    /** The entry of a write that starts now, or null when a suspend of the project waits or runs. */
    public static function begin(User $user): ?string
    {
        $entry = Str::random(20);
        $begun = self::mutate($user, static function (array $state) use ($entry): ?array {
            if ($state['suspends'] !== []) {
                return null;
            }
            $state['writes'][$entry] = time() + self::ENTRY_SECONDS;

            return $state;
        });
        if (! $begun) {
            return null;
        }
        // A request ended by a fatal error skips its finally blocks, not its shutdown functions.
        self::$open[$entry] = true;
        register_shutdown_function(static function () use ($user, $entry): void {
            if (isset(self::$open[$entry])) {
                try {
                    self::end($user, $entry);
                } catch (\Throwable) {
                    // the entry expires on its own
                }
            }
        });

        return $entry;
    }

    public static function end(User $user, string $entry): void
    {
        unset(self::$open[$entry]);
        self::mutate($user, static function (array $state) use ($entry): ?array {
            if (! isset($state['writes'][$entry])) {
                return null;
            }
            unset($state['writes'][$entry]);

            return $state;
        });
    }

    /**
     * Runs $suspend once no write of the project runs; a write that begins meanwhile is refused.
     *
     * @template T
     *
     * @param  Closure(): T  $suspend
     * @return T
     *
     * @throws ProjectBusyException when writes still run after the wait
     */
    public static function afterRunningOnes(User $user, Closure $suspend): mixed
    {
        $entry = Str::random(20);
        self::mutate($user, static function (array $state) use ($entry): array {
            $state['suspends'][$entry] = time() + self::ENTRY_SECONDS;

            return $state;
        });
        try {
            $deadline = microtime(true) + (float) config('projects.file_writes_wait_seconds', self::WAIT_SECONDS);
            while (self::state($user)['writes'] !== []) {
                if (microtime(true) >= $deadline) {
                    throw ProjectBusyException::fileWritesRunning((string) $user->username);
                }
                usleep(self::POLL_MICROSECONDS);
            }

            return $suspend();
        } finally {
            self::mutate($user, static function (array $state) use ($entry): array {
                unset($state['suspends'][$entry]);

                return $state;
            });
        }
    }

    /**
     * $change of the state under the project's mutex; it returns null to leave the state as it is. False when it did.
     *
     * @param  Closure(array{writes: array<string, int>, suspends: array<string, int>}): ?array{writes: array<string, int>, suspends: array<string, int>}  $change
     */
    private static function mutate(User $user, Closure $change): bool
    {
        return (bool) Cache::lock(self::key($user).':mutex', self::MUTEX_SECONDS)->block(self::MUTEX_SECONDS, static function () use ($user, $change): bool {
            $state = $change(self::state($user));
            if ($state === null) {
                return false;
            }
            Cache::put(self::key($user), $state, self::ENTRY_SECONDS);

            return true;
        });
    }

    /** @return array{writes: array<string, int>, suspends: array<string, int>} */
    private static function state(User $user): array
    {
        $state = Cache::get(self::key($user));
        $live = static fn (mixed $entries): array => array_filter(is_array($entries) ? $entries : [], static fn (mixed $until): bool => is_int($until) && $until > time());

        return ['writes' => $live($state['writes'] ?? []), 'suspends' => $live($state['suspends'] ?? [])];
    }

    private static function key(User $user): string
    {
        return "project-file-writes:{$user->id}";
    }
}
