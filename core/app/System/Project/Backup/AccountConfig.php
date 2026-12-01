<?php

namespace App\System\Project\Backup;

use App\Lib\Backup\ArchivePriority;
use App\Support\JobBudget;
use App\System\Privileged;
use App\System\Project as UserProject;
use Throwable;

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
        $this->discardAside();
        $files->extract($archivePath, self::INCOMING);
        try {
            $this->replaceWithIncoming();
        } catch (Throwable $e) {
            $this->discardIncoming();

            throw $e;
        }
        if (! $keepAside) {
            $this->discardAside();
        }
    }

    /**
     * {@see restore()} into the account the archive was taken of: what an archive leaves out is not the backup's to
     * replace and stays, and the directory replaced stays aside for {@see rollBack()} or {@see discardAside()}.
     */
    public function restoreInPlace(string $archivePath, ProjectFiles $files): void
    {
        $this->restore($archivePath, $files, keepAside: true);
        $this->moveLeftOut($this->path(self::ASIDE), $this->path(self::DIRECTORY));
    }

    private function replaceWithIncoming(): void
    {
        $live = $this->path(self::DIRECTORY);
        $system = $this->project->system();
        $system->exec($this->setAside($live));
        $system->exec(Privileged::hostFiles()->move($this->path(self::INCOMING), $live));
        $system->exec(Privileged::hostFiles()->changeMode(self::MODE, $live));
    }

    private function discardIncoming(): void
    {
        $this->project->system()->runProcess(Privileged::hostFiles()->removeTree($this->path(self::INCOMING)));
    }

    /** The directory as $source's account holds it now, without what an archive leaves out; nothing when it has none. */
    public function copyFrom(UserProject $source): void
    {
        $from = rtrim($source->homeDirPath(), '/').'/'.self::DIRECTORY;
        if (! $this->existsOnHost($from)) {
            return;
        }
        $live = $this->path(self::DIRECTORY);
        $system = $this->project->system();
        if (! $this->existsOnHost($live)) {
            $system->exec(Privileged::hostFiles()->makeDirectoryWithMode(self::MODE, $live));
        }
        $system->exec(Privileged::files()->mirrorExcluding($from.'/', $live.'/', self::leftOutOfCopy()), [], $this->deadline->stepSeconds());
        $system->exec(Privileged::hostFiles()->changeMode(self::MODE, $live));
    }

    /** @return list<string> {@see LEFT_OUT} as rsync reads it, from the directory itself */
    private static function leftOutOfCopy(): array
    {
        return array_map(static fn (string $entry): string => substr($entry, strlen(self::DIRECTORY)), self::LEFT_OUT);
    }

    /**
     * The directory {@see restore()} set aside, back in place with what {@see restoreInPlace()} kept out of it; the
     * account's own is left alone when no restore got that far.
     */
    public function rollBack(): void
    {
        if (! $this->existsOnHost($this->path(self::ASIDE))) {
            return;
        }
        $system = $this->project->system();
        $this->moveLeftOut($this->path(self::DIRECTORY), $this->path(self::ASIDE));
        $system->exec(Privileged::hostFiles()->removeTree($this->path(self::DIRECTORY)), [], JobBudget::CLEANUP_SECONDS);
        $system->exec(Privileged::hostFiles()->move($this->path(self::ASIDE), $this->path(self::DIRECTORY)), [], JobBudget::CLEANUP_SECONDS);
    }

    public function discardAside(): void
    {
        $this->project->system()->exec(Privileged::hostFiles()->removeTree($this->path(self::ASIDE)), [], JobBudget::CLEANUP_SECONDS);
    }

    /** Each entry of $from an archive leaves out moved into $to, unless $to holds one of that name. */
    private function moveLeftOut(string $from, string $to): void
    {
        $kept = $this->entriesOf($to);
        foreach (array_diff($this->leftOutIn($from), $kept) as $name) {
            $this->project->system()->exec(Privileged::hostFiles()->move($from.'/'.$name, $to.'/'.$name), [], JobBudget::CLEANUP_SECONDS);
        }
    }

    /** @return list<string> */
    private function leftOutIn(string $dir): array
    {
        return array_values(array_filter($this->entriesOf($dir), self::isLeftOut(...)));
    }

    private static function isLeftOut(string $name): bool
    {
        foreach (self::LEFT_OUT as $pattern) {
            if (fnmatch($pattern, self::DIRECTORY.'/'.$name)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> none for a directory that cannot be listed */
    private function entriesOf(string $dir): array
    {
        $listed = $this->project->system()->runProcess(Privileged::files()->listAllNames($dir));
        if (! $listed->isSuccessful()) {
            return [];
        }

        return array_values(array_filter(
            array_map(trim(...), explode("\n", $listed->getOutput())),
            static fn (string $name): bool => ! in_array($name, ['', '.', '..'], true),
        ));
    }

    /**
     * The live directory moved aside; an account without one gets an empty one there, so {@see rollBack()} can tell a
     * restore that replaced nothing from one that never ran.
     *
     * @return list<string>
     */
    private function setAside(string $live): array
    {
        return $this->existsOnHost($live)
            ? Privileged::hostFiles()->move($live, $this->path(self::ASIDE))
            : Privileged::hostFiles()->makeDirectoryWithMode(self::MODE, $this->path(self::ASIDE));
    }
}
