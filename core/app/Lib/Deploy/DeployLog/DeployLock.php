<?php

namespace App\Lib\Deploy\DeployLog;

use App\Exceptions\DeployAlreadyRunningException;
use App\Lib\DeployHook\Coalescing;
use App\Lib\Project\ProjectDeleter;
use RuntimeException;

/**
 * One deploy at a time per account: an advisory lock on a file in the account's
 * log directory, released by the kernel if the process dies.
 */
final class DeployLock
{
    /** What a delete writes into the lock file, so a refusal can say the project is going. */
    public const HOLDER_DELETE = 'delete';

    /** What a backup and a restore write, so a refusal started without a task can still name them. */
    public const HOLDER_BACKUP = 'backup';

    public const HOLDER_RESTORE = 'restore';

    /** What an env var apply writes, so a refusal without a task can still name who holds the lock. */
    public const HOLDER_ENV_VARS = 'env_vars';

    /** What a database export writes: it reads a database a rename or a push would move. */
    public const HOLDER_DB_EXPORT = 'database export';

    /** What an update writes while it brings a project up to date. A turn is short, so whoever comes meanwhile waits. */
    public const HOLDER_ENGINE_UPDATE = 'engine update';

    /** Longer than such a turn, which can recreate the application. */
    private const ENGINE_UPDATE_WAIT_SECONDS = 60;

    /** @var resource|null */
    private $handle = null;

    /** Accounts whose lock this very process holds: flock refuses a second open of the same file. */
    private static array $heldByThisProcess = [];

    /** acquireFor() made the account's directory just for this lock; release() removes it. */
    private bool $ownsDirectory = false;

    public function __construct(private readonly DeployLogPaths $paths) {}

    /**
     * Take an account's lock for work that writes no deploy log: a delete, or
     * the rebuild of a project on a plain template.
     *
     * @throws DeployAlreadyRunningException
     */
    public static function acquireFor(string $username, ?string $holder = null): self
    {
        $paths = new DeployLogPaths($username);
        $created = ! is_dir($paths->directory());
        LogStorage::ensureDirectory(DeployLogPaths::base());
        LogStorage::ensureDirectory($paths->directory());

        $lock = new self($paths);
        $lock->acquire($holder);
        $lock->ownsDirectory = $created;

        return $lock;
    }

    /**
     * @throws DeployAlreadyRunningException when another deploy holds it
     */
    public function acquire(?string $holder = null): void
    {
        $handle = LogStorage::open($this->paths->lock(), 'c');
        if ($handle === false) {
            throw new RuntimeException('Could not open deploy lock file.');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB) && ! $this->takenAfterEngineUpdate($handle)) {
            fclose($handle);
            throw new DeployAlreadyRunningException(self::busyMessage($this->paths->username));
        }

        self::writeHolder($handle, $holder);
        $this->handle = $handle;
        self::$heldByThisProcess[$this->paths->username] = true;
    }

    /**
     * The lock once an update's turn at the project is over; false when anything else holds it, or the turn goes on.
     *
     * @param  resource  $handle
     */
    private function takenAfterEngineUpdate($handle): bool
    {
        $username = $this->paths->username;
        $wait = (int) config('projects.engine_update_wait_seconds', self::ENGINE_UPDATE_WAIT_SECONDS);
        for ($step = $wait * 5; $step > 0 && ! self::heldByThisProcess($username) && self::heldBy($username) === self::HOLDER_ENGINE_UPDATE; $step--) {
            usleep(200_000);
        }

        return flock($handle, LOCK_EX | LOCK_NB);
    }

    /**
     * Every holder rewrites the file, so what a dead holder wrote never outlives it.
     *
     * @param  resource  $handle
     */
    private static function writeHolder($handle, ?string $holder): void
    {
        ftruncate($handle, 0);
        if ($holder !== null) {
            fwrite($handle, $holder);
        }
    }

    /**
     * Whether this process already holds the account's lock. flock refuses a second open of the
     * same file, so a nested repair cannot tell our own lock from another process's.
     */
    public static function heldByThisProcess(string $username): bool
    {
        return self::$heldByThisProcess[$username] ?? false;
    }

    /** What to tell a second writer: the holder's own name when the lock file carries one. */
    public static function busyMessage(string $username): string
    {
        return match (self::heldBy($username)) {
            self::HOLDER_BACKUP => 'A backup is already running for this user.',
            self::HOLDER_RESTORE => 'A restore is already running for this user.',
            self::HOLDER_ENV_VARS => 'The environment variables of this user are being applied.',
            self::HOLDER_DB_EXPORT => 'A database export is already running for this user.',
            self::HOLDER_ENGINE_UPDATE => 'An engine update is bringing the project of this user up to date.',
            default => 'A deployment is already running for this user.',
        };
    }

    /** What the account's current holder wrote into the lock; null when nobody holds it or it said nothing. */
    public static function heldBy(string $username): ?string
    {
        $lock = new self(new DeployLogPaths($username));
        if (! $lock->isHeld()) {
            return null;
        }
        $holder = @file_get_contents($lock->paths->lock());

        return is_string($holder) && $holder !== '' ? $holder : null;
    }

    /**
     * Wait while a delete holds the account's lock, checking five times a second for at most $seconds. A delete takes the
     * lock before it looks at the account's tasks, so a job whose task is already running finds it held by a delete that
     * is about to refuse ({@see ProjectDeleter::delete()}).
     *
     * @param  null|callable(): void  $pause  one step of the wait; a fifth of a second by default
     * @return bool false when a delete still holds it after $seconds
     */
    public static function waitWhileDeleting(string $username, int $seconds, ?callable $pause = null): bool
    {
        $pause ??= static fn () => usleep(200_000);
        for ($step = $seconds * 5; self::heldBy($username) === self::HOLDER_DELETE; $step--) {
            if ($step <= 0) {
                return false;
            }
            $pause();
        }

        return true;
    }

    /**
     * Whether some process holds the lock, without taking it: a deploy that died before finish() is still `running`,
     * but the kernel dropped its lock with it, so this tells the two apart. Opened for reading only: the lock of a
     * `pae` command is root's file, which a web worker may read and not write.
     */
    public function isHeld(): bool
    {
        if (is_resource($this->handle)) {
            return true;
        }

        $handle = @fopen($this->paths->lock(), 'r');
        if ($handle === false) {
            return false;
        }

        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return ! $free;
    }

    /**
     * Free the lock, then run the pushes {@see Coalescing} parked on it while it was held: whatever held it (a deploy, a
     * backup, the served tree's settle), a delivery it turned away is due the moment it is free.
     */
    public function release(): void
    {
        if ($this->unlock()) {
            Coalescing::runPendingFor($this->paths->username);
        }
    }

    /**
     * Free the lock without running what is parked on it: for a logger's destructor, which can run as the process shuts
     * down; a deploy it left unfinished is closed, and its parked pushes run, by {@see DeployLogger::settleOrphaned()}.
     */
    public function releaseQuietly(): void
    {
        $this->unlock();
    }

    /** Whether this lock was held and has been released. */
    private function unlock(): bool
    {
        if (! is_resource($this->handle)) {
            $this->handle = null;

            return false;
        }
        if ($this->ownsDirectory) {
            $this->removeLockDirectory();
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        unset(self::$heldByThisProcess[$this->paths->username]);
        $this->handle = null;

        return true;
    }

    /**
     * An account that writes no deploy log keeps no directory for one. A delete removes the account's logs, this file
     * with them, before it lets go: what the path names by then is the lock of a project made again under the name,
     * and removing it makes that project's running deploy look like one whose process is gone.
     */
    private function removeLockDirectory(): void
    {
        if (! $this->pathNamesHeldFile()) {
            return;
        }
        @unlink($this->paths->lock());
        @rmdir($this->paths->directory());
    }

    private function pathNamesHeldFile(): bool
    {
        $held = is_resource($this->handle) ? @fstat($this->handle) : false;
        clearstatcache(true, $this->paths->lock());
        $named = @stat($this->paths->lock());

        return is_array($held) && is_array($named) && $held['dev'] === $named['dev'] && $held['ino'] === $named['ino'];
    }
}
