<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\LogStorage;
use App\Models\User;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * One change to a project's WordPress install at a time, so parallel plugin updates or wp-config writes never
 * overwrite each other. A second change waits its turn, as WpCli's installs and updates do; one still waiting after
 * {@see WpCli::UPGRADER_LOCK_WAIT_SECONDS} is refused with 409. A change is refused while a backup or restore of the
 * project is queued or running, and none starts while it runs, so a backup never holds half of an update and a
 * restore never replaces files under one.
 */
class WordPressChangeLock
{
    /** How often a waiting change tries the lock again. */
    private const RETRY_MICROSECONDS = 200_000;

    public function __construct(private readonly ProjectRebuild $rebuild) {}

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws ProjectBusyException
     */
    public function hold(User $user, callable $change): mixed
    {
        $paths = new DeployLogPaths($user->username);
        LogStorage::ensureDirectory($paths->directory());
        $handle = @fopen($paths->wordpressLock(), 'c');
        if ($handle === false) {
            throw new ServiceUnavailableHttpException(null, 'Could not lock the WordPress install; try again.');
        }
        $deadline = microtime(true) + max(0, (int) config('wordpress.change_lock_wait_seconds', WpCli::UPGRADER_LOCK_WAIT_SECONDS));
        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);

                throw ProjectBusyException::wordpressChanging($user->username);
            }
            usleep(self::RETRY_MICROSECONDS);
        }
        try {
            return $this->rebuild->whileNoBackup($user, $change);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
