<?php

namespace App\Lib\Deploy\DeployLog;

use App\Lib\Deploy\SafeName;

/**
 * Paths under storage/logs/deploy/{username}: `{deployId}.log` (JSON lines), `latest.json` (status pointer),
 * `plan.json` (the running deploy's plan and outcome), `.deploy.lock` (one deploy at a time), `.queue.lock`
 * (one request queueing or starting one) and `.wordpress.lock` (one request changing the WordPress install). Beside
 * the directories, `{username}.deleting` is held while a delete of that name runs.
 */
final class DeployLogPaths
{
    public const LOG_EXTENSION = '.log';

    private const LATEST_FILE = 'latest.json';

    private const PLAN_FILE = 'plan.json';

    private const LOCK_FILE = '.deploy.lock';

    private const QUEUE_LOCK_FILE = '.queue.lock';

    private const WORDPRESS_LOCK_FILE = '.wordpress.lock';

    private const CANCEL_LOCK_FILE = '.cancel.lock';

    private const DELETING_SUFFIX = '.deleting';

    /** Every path here is built from the username, so it is validated once, here. */
    public function __construct(public readonly string $username)
    {
        self::assertSafeName($username, 'username for deploy log');
    }

    public static function base(): string
    {
        return storage_path('logs/deploy');
    }

    public static function userDir(string $username): string
    {
        return (new self($username))->directory();
    }

    public static function assertSafeName(string $name, string $subject): void
    {
        SafeName::assert($name, $subject);
    }

    public function directory(): string
    {
        return self::base().'/'.$this->username;
    }

    public function log(string $deployId): string
    {
        return $this->directory().'/'.$deployId.self::LOG_EXTENSION;
    }

    public function latest(): string
    {
        return $this->directory().'/'.self::LATEST_FILE;
    }

    public function plan(): string
    {
        return $this->directory().'/'.self::PLAN_FILE;
    }

    public function lock(): string
    {
        return $this->directory().'/'.self::LOCK_FILE;
    }

    /** Outside the account's directory, which the delete removes with the logs before it has finished. */
    public function deletingLock(): string
    {
        return self::base().'/'.$this->username.self::DELETING_SUFFIX;
    }

    public function queueLock(): string
    {
        return $this->directory().'/'.self::QUEUE_LOCK_FILE;
    }

    public function wordpressLock(): string
    {
        return $this->directory().'/'.self::WORDPRESS_LOCK_FILE;
    }

    public function cancelLock(): string
    {
        return $this->directory().'/'.self::CANCEL_LOCK_FILE;
    }

    /**
     * @return list<string> absolute paths, newest id last
     */
    public function logFiles(): array
    {
        return glob($this->directory().'/*'.self::LOG_EXTENSION) ?: [];
    }
}
