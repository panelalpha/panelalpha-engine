<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\LogStorage;
use App\Lib\Deploy\SafeName;
use RuntimeException;

/**
 * A project name whose delete has not finished. The delete's deploy lock goes with the project's logs, before its row
 * and before the cleanup that works by name, so a project created under the name in between would pass the name check
 * and then lose its home, token scopes and vault entries to the rest of that delete. This lock lives outside the logs,
 * and the kernel drops it if the deleting process dies.
 */
final class NameBeingDeleted
{
    /** @var resource|null */
    private $handle;

    /** @param  resource  $handle */
    private function __construct(private readonly string $path, $handle)
    {
        $this->handle = $handle;
    }

    /**
     * Taken by a delete that already holds the account's deploy lock, so no other delete of the name holds this.
     *
     * @throws ProjectBusyException
     */
    public static function hold(string $username): self
    {
        $path = (new DeployLogPaths($username))->deletingLock();
        LogStorage::ensureDirectory(DeployLogPaths::base());
        $handle = LogStorage::open($path, 'c');
        if ($handle === false) {
            throw new RuntimeException('Could not open the delete lock file.');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw ProjectBusyException::deleting($username);
        }

        return new self($path, $handle);
    }

    /** The file goes first: a check that opened it before then finds the lock free once this returns. */
    public function release(): void
    {
        if (! is_resource($this->handle)) {
            return;
        }
        if ($this->pathNamesHeldFile()) {
            @unlink($this->path);
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    /** Opened for reading only: a delete run by `pae` as root leaves a file a web worker may read and not write. */
    public static function isHeld(string $username): bool
    {
        if (! SafeName::isSafe($username)) {
            return false;
        }
        $handle = @fopen((new DeployLogPaths($username))->deletingLock(), 'r');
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
     * For a request about to give the name to a new project; asked after the name was found free of a project row, as
     * the delete takes this lock before it removes the row.
     *
     * @throws ProjectBusyException 409 while a delete of the name runs
     */
    public static function refuse(string $username): void
    {
        if (self::isHeld($username)) {
            throw ProjectBusyException::deleting($username);
        }
    }

    private function pathNamesHeldFile(): bool
    {
        $held = is_resource($this->handle) ? @fstat($this->handle) : false;
        clearstatcache(true, $this->path);
        $named = @stat($this->path);

        return is_array($held) && is_array($named) && $held['dev'] === $named['dev'] && $held['ino'] === $named['ino'];
    }
}
