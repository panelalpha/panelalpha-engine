<?php

namespace App\System\Project\Backup;

use App\Support\JobBudget;
use Throwable;

/** Databases put back from dumps, each behind a dump of its own state taken first, so a failure can undo them all. */
final class DatabaseRestore
{
    /** @var array<string, string> database name => pre-restore dump */
    private array $undo = [];

    /** @var array<string, true> databases that were not on the server and were created for the restore */
    private array $created = [];

    private bool $undoFailed = false;

    public function __construct(
        private DumpedDatabases $databases,
        private string $directory,
        private string $dumpPrefix = 'pre-restore-',
    ) {}

    /** A database whose own restore fails is put back from its pre-restore dump at once and left out of rollBack(). */
    public function restore(string $name, string $sqlGzPath): void
    {
        $this->restoreBehindDump($name, fn () => $this->databases->restore($name, $sqlGzPath));
    }

    /** restore() of $name filled by $load, such as a dump taken in another project loaded with its names rewritten. */
    public function restoreBehindDump(string $name, callable $load): void
    {
        $preRestoreDump = $this->directory.$this->dumpPrefix.$name.'.sql.gz';
        try {
            $this->databases->dump($name, $preRestoreDump);
        } catch (Throwable $e) {
            if (! $this->isMissing($name)) {
                throw $e;
            }
            $this->restoreIntoNew($name, $load);

            return;
        }
        $this->undo[$name] = $preRestoreDump;
        try {
            $load();
        } catch (Throwable $e) {
            $this->attempt(fn () => $this->databases->restore($name, $preRestoreDump, JobBudget::CLEANUP_SECONDS));
            unset($this->undo[$name]);
            throw $e;
        }
    }

    public function rollBack(): void
    {
        foreach ($this->undo as $name => $dumpPath) {
            $this->attempt(fn () => $this->databases->restore($name, $dumpPath, JobBudget::CLEANUP_SECONDS));
        }
        foreach (array_keys($this->created) as $name) {
            $this->attempt(fn () => $this->databases->drop($name));
        }
    }

    /** Only when the server says so: a dump that failed for any other reason still fails the restore. */
    private function isMissing(string $name): bool
    {
        try {
            return ! $this->databases->exists($name);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A database lost from the server has no state to dump, and that dump would fail every restore of it. It is created
     * for the backup to fill; undoing that removes it again, as it was.
     */
    private function restoreIntoNew(string $name, callable $load): void
    {
        $this->databases->create($name);
        $this->created[$name] = true;
        try {
            $load();
        } catch (Throwable $e) {
            $this->attempt(fn () => $this->databases->drop($name));
            unset($this->created[$name]);
            throw $e;
        }
    }

    public function undoFailed(): bool
    {
        return $this->undoFailed;
    }

    /** Run one undo step; a failure is recorded, not thrown. */
    private function attempt(callable $step): void
    {
        try {
            $step();
        } catch (Throwable) {
            $this->undoFailed = true;
        }
    }
}
