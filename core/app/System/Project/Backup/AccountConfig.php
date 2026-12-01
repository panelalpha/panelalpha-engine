<?php

namespace App\System\Project\Backup;

use App\Lib\Backup\ArchivePriority;
use App\Support\JobBudget;
use App\System\Privileged;

/** A container account's ~/.panelalpha: the credentials and settings its app was set up with, which no rebuild recreates. */
class AccountConfig extends AccountHome
{
    public const string DIRECTORY = '.panelalpha';

    private const string INCOMING = '.panelalpha.incoming';

    private const string ASIDE = '.panelalpha.pre-restore';

    private const string MODE = '700';

    /**
     * Archives dropped for a deploy, their scratch folders and cron's logs, and the Cloudflare tunnel token an older
     * start wrote, a credential for another service: the project's state is the rest.
     */
    private const array LEFT_OUT = [
        self::DIRECTORY.'/archives',
        self::DIRECTORY.'/archive-extract-*',
        self::DIRECTORY.'/cron',
        self::DIRECTORY.'/cloudflared.env',
    ];

    public function exists(): bool
    {
        return $this->existsOnHost($this->path(self::DIRECTORY));
    }

    public function archive(string $dest): void
    {
        $this->project->system()->exec(
            ArchivePriority::configured()->createArchive($this->home(), $dest, self::DIRECTORY, self::LEFT_OUT),
            [],
            $this->deadline->stepSeconds(),
        );
    }

    /**
     * The archived directory in place of the account's own: unpacked by root away from the home, handed to the account,
     * and moved in whole, private to the account as a deploy keeps it. With $keepAside the one it replaced stays aside
     * for {@see rollBack()} or {@see discardAside()}.
     */
    public function restore(string $archivePath, ProjectFiles $files, bool $keepAside = false): void
    {
        $files->extract($archivePath, self::INCOMING);
        $live = $this->path(self::DIRECTORY);
        $this->discardAside();
        if ($this->existsOnHost($live)) {
            $this->project->system()->exec(Privileged::hostFiles()->move($live, $this->path(self::ASIDE)));
        }
        $this->project->system()->exec(Privileged::hostFiles()->move($this->path(self::INCOMING), $live));
        $this->project->system()->exec(Privileged::hostFiles()->changeMode(self::MODE, $live));
        if (! $keepAside) {
            $this->discardAside();
        }
    }

    /** The directory {@see restore()} replaced, back in place; none when there was none. */
    public function rollBack(): void
    {
        $system = $this->project->system();
        $system->exec(Privileged::hostFiles()->removeTree($this->path(self::DIRECTORY)), [], JobBudget::CLEANUP_SECONDS);
        if ($this->existsOnHost($this->path(self::ASIDE))) {
            $system->exec(Privileged::hostFiles()->move($this->path(self::ASIDE), $this->path(self::DIRECTORY)), [], JobBudget::CLEANUP_SECONDS);
        }
    }

    public function discardAside(): void
    {
        $this->project->system()->exec(Privileged::hostFiles()->removeTree($this->path(self::ASIDE)), [], JobBudget::CLEANUP_SECONDS);
    }
}
