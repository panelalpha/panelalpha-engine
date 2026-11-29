<?php

namespace App\System\Project\Backup;

use App\Lib\Backup\ArchivePriority;

/** A container account's ~/.panelalpha: the credentials and settings its app was set up with, which no rebuild recreates. */
class AccountConfig extends AccountHome
{
    public const string DIRECTORY = '.panelalpha';

    /** Archives dropped for a deploy, their scratch folders and cron's logs: the project's state is the rest. */
    private const array TRANSIENT = [
        self::DIRECTORY.'/archives',
        self::DIRECTORY.'/archive-extract-*',
        self::DIRECTORY.'/cron',
    ];

    public function exists(): bool
    {
        return $this->existsOnHost($this->path(self::DIRECTORY));
    }

    public function archive(string $dest): void
    {
        $this->project->system()->exec(
            ArchivePriority::configured()->createArchive($this->home(), $dest, self::DIRECTORY, self::TRANSIENT),
            [],
            $this->deadline->stepSeconds(),
        );
    }
}
