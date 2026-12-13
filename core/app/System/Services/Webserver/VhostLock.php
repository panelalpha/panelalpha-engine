<?php

namespace App\System\Services\Webserver;

use App\Models\Domain;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One change of the host's vhosts and the files they name at a time. A vhost names its domain's certificate, key and
 * log directory, and `nginx -t` loads all of them for every site on the host, so a render racing another project's
 * add or remove (two writers of one certificate and key, or a vhost naming a log directory just removed) fails
 * `nginx -t` for the whole host.
 *
 * Adding, rebuilding and removing a domain hold the lock for the whole change; a render of many domains takes it for
 * each one, so one long render does not hold every other change back, and skips a domain removed while it waited.
 * The lock is re-entered freely inside its holder. A change that waits longer than {@see WAIT_SECONDS} goes ahead
 * without it. A cache that cannot hold the lock at all hands it to a file lock ({@see fileLock()}).
 */
final class VhostLock
{
    public const string KEY = 'webserver:vhosts';

    /** How long the lock lives if its holder dies: longer than a domain change and its reloads. */
    public const int LOCK_SECONDS = 300;

    /** Tests shorten it with config `webserver.vhost_lock_wait_seconds`. */
    public const int WAIT_SECONDS = 60;

    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public static function run(callable $change): mixed
    {
        if (self::$depth > 0) {
            return $change();
        }

        $wait = (int) config('webserver.vhost_lock_wait_seconds', self::WAIT_SECONDS);
        $lock = Cache::lock(self::KEY, self::LOCK_SECONDS);
        $held = false;
        $file = null;
        try {
            $held = $lock->block($wait);
        } catch (LockTimeoutException) {
            Log::warning('Changing the vhosts without their lock: another change still held it after the wait.');
        } catch (\Throwable $e) {
            $file = self::fileLock($wait, $e);
        }

        self::$depth++;
        try {
            return $change();
        } finally {
            self::$depth--;
            if ($held) {
                $lock->release();
            }
            if ($file !== null) {
                flock($file, LOCK_UN);
                fclose($file);
            }
        }
    }

    /**
     * The same exclusion on a file of its own, for a cache that cannot hold the lock at all (its file written by root
     * through the operator CLI cannot be opened by the engine). A file root created is still locked through a
     * read-only handle.
     *
     * @return resource|null the locked file, or null when the change goes ahead without a lock
     */
    private static function fileLock(int $wait, \Throwable $cause)
    {
        $path = self::lockFile();
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            $handle = @fopen($path, 'r');
        }
        if ($handle === false) {
            Log::warning("Changing the vhosts without their lock: it could not be taken: {$cause->getMessage()}; nor could {$path} be opened.");

            return null;
        }

        $deadline = microtime(true) + $wait;
        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                Log::warning("Changing the vhosts without their lock: another change still held {$path} after the wait.");

                return null;
            }
            usleep(100_000);
        }
        Log::warning("The vhosts lock could not be taken in the cache ({$cause->getMessage()}), so {$path} holds it instead.");

        return $handle;
    }

    /** Tests point it elsewhere with config `webserver.vhost_lock_file`. */
    public static function lockFile(): string
    {
        return (string) config('webserver.vhost_lock_file', storage_path('framework/vhosts.lock'));
    }

    /**
     * Whether a render that loaded $domain earlier should still write its vhost: not once the row is gone, as its
     * removal has taken away the log directory and certificate the vhost would name. A model never saved is rendered.
     */
    public static function stillStored(Domain $domain): bool
    {
        if (! $domain->exists || $domain->getKey() === null) {
            return true;
        }

        return Domain::query()->whereKey($domain->getKey())->exists();
    }
}
