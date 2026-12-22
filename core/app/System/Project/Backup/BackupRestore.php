<?php

namespace App\System\Project\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Lib\Task\TaskStep;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use App\System\Project\Backup;
use App\System\Project\Dind\VolumeArchive;
use App\System\Project\OtherDomainRoots;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Project\PhpHosting\WpConfigRestriction;
use App\System\Services\Webserver\LiteSpeedPhpCookieIsolation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a completed backup's items back; the first failure undoes every item restored before it. A container project
 * restored in place gets its ~/.panelalpha back with its files: the directory holds what the run file in ~/project
 * starts with, so the two come back together or not at all ({@see RestoredInPlace} for what then wins).
 */
final class BackupRestore
{
    private const string PROJECT_INCOMING = 'project.incoming';

    public const string PROJECT_PRE_RESTORE = 'project.pre-restore';

    /** The key of restore_details naming the run's volume work directory. */
    public const string VOLUME_RUN = 'volume_run';

    private const string MYSQL = 'database';

    private const string PGSQL = 'pgsql_database';

    /** The most of an error the backup and the task keep. */
    private const int ERROR_CHARS = 2000;

    /** Set by a restore rollback step that failed; a stopped stack then stays stopped. */
    private bool $rollbackStepFailed = false;

    private ?DatabaseRestore $databaseRestore = null;

    private ?DatabaseRestore $pgsqlRestore = null;

    /** Whether this restore replaced the account's ~/.panelalpha, which then waits aside. */
    private bool $accountConfigReplaced = false;

    /** Whether the restore started the app again; one stopped on request, or not running, stays stopped. */
    private bool $appStarted = false;

    /** @var list<string> */
    private array $skippedPaths = [];

    /** The database the site ran on before an in-place classic restore (DB_NAME of its wp-config.php), if known. */
    private ?string $siteDatabase = null;

    /** The MySQL user and password the site connected with before an in-place classic restore, if known. */
    private ?string $siteUser = null;

    private ?string $sitePassword = null;

    /** The run's name for its work directory in each volume it restores ({@see VolumeArchive::workDir()}). */
    private string $volumeRun = '';

    private StagingDirectory $staging;

    private BackupTransfer $transfer;

    /**
     * @param  \Closure(): BackupStorage  $storage
     * @param  (\Closure(string): void)|null  $step  told each step, for the task's log
     */
    public function __construct(
        private UserProject $project,
        private BackupRecord $record,
        JobDeadline $deadline,
        private ProjectContent $content,
        private AppStack $stack,
        private \Closure $storage,
        private ?RestoreCopy $copy = null,
        private ?\Closure $step = null,
    ) {
        $this->staging = new StagingDirectory($project);
        $this->transfer = new BackupTransfer($record, $deadline);
    }

    public function restoreDind(array $only, array $exclude, bool $deleteExistingFiles = true): void
    {
        $record = $this->record;
        $this->rollbackStepFailed = false;
        $this->accountConfigReplaced = false;
        $this->appStarted = false;
        $this->volumeRun = self::volumeRunOf($record, $this->copy !== null);

        try {
            $storage = ($this->storage)();
            $selectedItems = $this->restorableItems($only, $exclude);
            if (! $deleteExistingFiles && $this->findItemByType($selectedItems, 'files') !== null) {
                // ~/project only comes back by a swap; nothing may be stopped or replaced for a restore that cannot keep them.
                throw new \RuntimeException('A container project\'s files are restored by swapping ~/project for the backup\'s copy, so the files there now cannot be kept; nothing was restored.');
            }

            $this->project->system()->filesystem()->assertFreeSpace(
                $this->sumSelectedBytes($selectedItems->concat($this->accountStateItems($selectedItems))),
            );

            $this->announce($selectedItems);
            if ($this->copy === null) {
                $this->step('Stopping the app while it is restored');
            }
            $this->withStackStopped(
                $record->id,
                fn (string $stagingDir) => $this->restoreWhileStopped($selectedItems, $storage, $stagingDir),
            );
            if ($this->copy === null) {
                $this->step($this->appStarted ? 'The app is started again' : 'The app was not running, so it stays stopped');
            }

            $this->saveStatus('completed');
        } catch (Throwable $e) {
            $this->saveStatus('failed', $e->getMessage());
            $this->copy?->failed($e);
        }
    }

    /**
     * The run name an in-place restore recorded when it started, so a dead worker's rollback finds its work directory
     * ({@see Backup::failInterruptedRestore()}); a copy, or a restore that recorded none, gets one of its own.
     */
    public static function volumeRunOf(BackupRecord $record, bool $copy = false): string
    {
        $recorded = $copy ? null : (($record->restore_details ?? [])[self::VOLUME_RUN] ?? null);

        return is_string($recorded) && preg_match('/^[a-z0-9]{1,32}$/D', $recorded) === 1 ? $recorded : VolumeArchive::newRun();
    }

    /**
     * Classic restore: no stack to stop, the databases come back through their own servers and the home is swapped or overwritten.
     * A copy stages under its own name, so a restore of the same backup in place never shares its directory.
     */
    public function restoreClassic(array $only, array $exclude, bool $deleteExistingFiles): void
    {
        $record = $this->record;
        $this->rollbackStepFailed = false;
        $stagingDir = $this->staging->path($this->project->username(), $record->id);

        try {
            $storage = ($this->storage)();
            $selectedItems = $this->restorableItems($only, $exclude);

            $this->project->system()->filesystem()->assertFreeSpace(
                $this->sumSelectedBytes($selectedItems),
            );
            $this->staging->ensure($stagingDir);

            $this->announce($selectedItems);
            $stagedPaths = $this->download($selectedItems, $storage, $stagingDir);
            $this->copy?->checkStaged($selectedItems, $stagedPaths);
            $this->copy?->assertFitsDiskLimit($selectedItems, $stagedPaths);
            $this->assertFitsInodeLimit($selectedItems, $stagedPaths, $deleteExistingFiles);
            $this->restoreClassicItems($selectedItems, $stagedPaths, $stagingDir, $deleteExistingFiles);

            $this->saveStatus('completed');
        } catch (Throwable $e) {
            $this->saveStatus('failed', $e->getMessage());
            $this->copy?->failed($e);
        } finally {
            $this->staging->clean($stagingDir);
        }
    }

    /**
     * Databases go first, each behind its own pre-restore dump, so a failed import or a failed
     * file restore puts back every database restored so far before the old home is discarded.
     *
     * @param  Collection<int, BackupItem>  $selectedItems
     * @param  array<int, string>  $stagedPaths
     */
    private function restoreClassicItems(
        Collection $selectedItems,
        array $stagedPaths,
        string $stagingDir,
        bool $deleteExistingFiles,
    ): void {
        $databases = $this->startDatabaseRestore($stagingDir);
        $pgsqlDatabases = $this->startPgsqlRestore($stagingDir);
        $this->readSiteConnection();

        try {
            $this->restoreClassicDatabases($selectedItems, $stagedPaths, $databases, $pgsqlDatabases);

            $filesItem = $this->findItemByType($selectedItems, 'files');
            if ($filesItem !== null) {
                $this->step($deleteExistingFiles ? 'Putting the files back' : 'Putting the files back over the ones there now');
                $this->restoreClassicFiles($stagedPaths[$filesItem->id], $deleteExistingFiles);
                $this->keepSiteOnItsDatabase();
                $this->keepSiteOnItsPassword();
            }
        } catch (Throwable $e) {
            $databases->rollBack();
            $pgsqlDatabases->rollBack();

            throw $this->restoreFailure($e);
        }
    }

    private function restoreClassicFiles(string $archivePath, bool $deleteExistingFiles): void
    {
        if (! $deleteExistingFiles) {
            $this->mergeClassicFiles($archivePath);

            return;
        }

        $home = $this->content->home;
        $incoming = '.restore-'.$this->record->id;
        $aside = self::homeAside($this->record->id);
        $skip = [$incoming, $aside];

        $home->removeEntry($incoming);
        $home->removeEmptyAside($aside);
        $home->extract($archivePath, $home->path($incoming));

        try {
            $home->swap($incoming, $aside, $skip, $this->keptHomeEntries());
        } catch (Throwable $e) {
            $this->attemptRollback(fn () => $home->rollback($incoming, $aside));

            throw $e;
        }

        if (! $this->keepsAside()) {
            $home->discardAside($aside);
        }
        $this->handHomeToAccount();
    }

    /**
     * The home entries a replacing restore leaves where they are unless the backup brings its own: the other domains'
     * directories, the PHP prepend a LiteSpeed vhost names and, in place, the main site's. A backup taken before the
     * main domain was switched or its document root moved holds no copy of that directory, and replacing the home would
     * leave the main domain answering 404.
     *
     * @return list<string>
     */
    private function keptHomeEntries(): array
    {
        $account = $this->project->model();
        $entries = [...OtherDomainRoots::entries($account), LiteSpeedPhpCookieIsolation::FILENAME];
        $site = $this->copy === null ? OtherDomainRoots::siteEntry($account) : null;

        return $site === null ? $entries : array_values(array_unique([...$entries, $site]));
    }

    /**
     * The directories a restore that kept existing files left as they were, as the account does not own them.
     *
     * @return list<string>
     */
    public function skippedPaths(): array
    {
        return $this->skippedPaths;
    }

    /** Where a classic restore moves the home it replaces. */
    public static function homeAside(int $backupId): string
    {
        return '.pre-restore-'.$backupId;
    }

    private function keepsAside(): bool
    {
        return $this->copy?->keepsAside() ?? false;
    }

    /** The scratch directory goes whether the merge lands or not; the live home is only ever added to. */
    private function mergeClassicFiles(string $archivePath): void
    {
        $home = $this->content->home;
        $incoming = '.restore-'.$this->record->id;

        $home->removeEntry($incoming);
        try {
            $this->skippedPaths = $home->merge($archivePath, $incoming);
        } finally {
            $home->removeEntry($incoming);
        }

        $this->handHomeToAccount();
    }

    /**
     * Hands the restored home back and restricts its wp-config.php files again, since a backup restores the mode
     * it recorded. An account without its own Linux user is skipped.
     */
    private function handHomeToAccount(): void
    {
        $this->project->fixPermissions();
        $runtime = $this->project->runtime();
        $account = $this->project->model();
        if ($runtime instanceof PhpHosting && $account->getUid() !== null && $account->getGid() !== null) {
            (new WpConfigRestriction($runtime))->apply();
        }
        if ($this->copy === null) {
            $this->followRestoredOpenBasedir();
        }
    }

    /** The backup brings each site's own PHP settings. The files are back either way, so a failure is only logged. */
    private function followRestoredOpenBasedir(): void
    {
        try {
            $this->project->system()->webserver()->followOpenBasedir($this->project->model());
        } catch (Throwable $e) {
            Log::warning("The vhosts of {$this->project->username()} were not rendered after its restore: {$e->getMessage()}");
        }
    }

    /**
     * @param  Collection<int, BackupItem>  $selectedItems
     * @param  array<int, string>  $stagedPaths
     */
    private function restoreClassicDatabases(
        Collection $selectedItems,
        array $stagedPaths,
        DatabaseRestore $databases,
        DatabaseRestore $pgsqlDatabases,
    ): void {
        foreach ($selectedItems as $item) {
            $type = $item->details['type'] ?? null;
            $name = (string) ($item->details['name'] ?? '');
            if ($type === self::MYSQL) {
                $name = $this->renamedDatabase($name) ?? $this->renamedSiteDatabase($name, $stagedPaths[$item->id]);
                $this->restoreMysqlDatabaseItem($databases, $name, $stagedPaths[$item->id]);
            } elseif ($type === self::PGSQL) {
                $this->restorePgsqlDatabaseItem($pgsqlDatabases, $name, $stagedPaths[$item->id]);
            }
        }
    }

    /**
     * The database of the project a backup's database is restored into in place once the engine renamed it, or null.
     * A name the project uses again, or one the backup holds a dump of too, keeps its own.
     */
    private function renamedDatabase(string $name): ?string
    {
        if ($this->copy !== null || $this->content->databases->hasRow($name)) {
            return null;
        }
        $current = $this->content->databases->renamedTo($name);
        if ($current === null || $this->backupHoldsDatabase($current)) {
            return null;
        }
        $this->step("The database {$name} in the backup has been renamed {$current}; restoring it into {$current}");

        return $current;
    }

    private function backupHoldsDatabase(string $name): bool
    {
        return $this->record->items->contains(
            static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === self::MYSQL && ($item->details['name'] ?? null) === $name,
        );
    }

    /**
     * The database a backup's only MySQL database is restored into in place: the site's database under its current
     * name when the one in the backup was renamed since (no row of the project has the old name any more, the site
     * runs on another of the project's own, and the dump is a WordPress one). Any other database keeps its name: a dump
     * of one the project deleted never lands on the site's, and `DB_NAME`, which the project writes, never picks another
     * project's.
     */
    private function renamedSiteDatabase(string $name, string $sqlGzPath): string
    {
        $site = $this->siteDatabase;
        if ($this->copy !== null || $site === null || $site === $name || $this->content->databases->hasRow($name)
            || ! $this->content->databases->hasRow($site)
            || $this->mysqlDatabasesInBackup() !== 1 || ! (new WordPressDump($sqlGzPath))->isOne()) {
            return $name;
        }
        $this->step("The database {$name} in the backup is now {$site}; restoring it into {$site}");

        return $site;
    }

    private function mysqlDatabasesInBackup(): int
    {
        return $this->record->items
            ->filter(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === self::MYSQL)
            ->count();
    }

    /**
     * The restored files carry the wp-config.php of the backup, which names the database under the name it had then.
     * When that database is no longer the account's, the site is pointed back at the one it ran on, instead of
     * answering "Error establishing a database connection".
     */
    private function keepSiteOnItsDatabase(): void
    {
        $before = $this->siteDatabase;
        if ($this->copy !== null || $before === null) {
            return;
        }
        $site = app(SiteDatabase::class);
        $account = $this->project->model();
        $after = $site->nameOf($account);
        if ($after === null || $after === $before || $this->content->databases->hasRow($after)) {
            return;
        }
        $this->step("The restored wp-config.php names the database {$after}, which the project no longer has; it is pointed at {$before} again");
        try {
            $site->pointAt($account, $before);
        } catch (Throwable $e) {
            // The files and databases are back; a failed edit is reported, not rolled back over them.
            $this->step("Pointing wp-config.php at {$before} failed: {$e->getMessage()}; set DB_NAME to {$before} by hand");
        }
    }

    private function readSiteConnection(): void
    {
        $this->siteDatabase = $this->siteUser = $this->sitePassword = null;
        if ($this->copy !== null) {
            return;
        }
        $site = app(SiteDatabase::class);
        $account = $this->project->model();
        $this->siteDatabase = $site->nameOf($account);
        $this->siteUser = $site->userOf($account);
        $this->sitePassword = $site->passwordOf($account);
    }

    /**
     * A database restore leaves the MySQL user's password as it is, so the restored wp-config.php holds an older one
     * when it was changed since the backup. The site connects with the one it used before the restore again, only when
     * it still names the same MySQL user and that user is one of the project's. A failure is logged without its message,
     * which may carry the password.
     */
    private function keepSiteOnItsPassword(): void
    {
        $before = $this->sitePassword;
        if ($this->copy !== null || $before === null || $this->siteUser === null) {
            return;
        }
        $site = app(SiteDatabase::class);
        $account = $this->project->model();
        if ($site->userOf($account) !== $this->siteUser || $site->passwordOf($account) === $before) {
            return;
        }
        if (! $account->mysqlUsers()->where('user', $this->siteUser)->exists()) {
            return;
        }
        $this->step("The restored wp-config.php holds an older password of the MySQL user {$this->siteUser}; it is set to the user's current one again");
        try {
            $site->usePassword($account, $before);
        } catch (Throwable) {
            $this->step("Setting DB_PASSWORD in wp-config.php failed; change the password of the MySQL user {$this->siteUser} to set it");
        }
    }

    /** A database restored in place whose row was dropped since the dump gets it back; a copy's gets one of its own. */
    private function restoreMysqlDatabaseItem(DatabaseRestore $databases, string $name, string $sqlGzPath): void
    {
        if ($this->copy === null) {
            if (! $this->content->databases->hasRow($name)) {
                $this->content->databases->assertRoomFor($name);
            }
            $this->content->databases->ensureRow($name);
        }
        $this->restoreDatabaseItem($databases, $name, $sqlGzPath);
    }

    /**
     * @return Collection<int, BackupItem>
     */
    private function restorableItems(array $only, array $exclude): Collection
    {
        $restored = $this->record->items->filter(static fn (BackupItem $item): bool => $item->isRestored())->values();
        $selectedItems = ItemFilter::select($restored, $only, $exclude);
        if (
            $selectedItems->isEmpty()
            && (ItemFilter::isNonEmpty($only) || ItemFilter::isNonEmpty($exclude))
        ) {
            throw new \RuntimeException('No backup items match the restore filter');
        }
        foreach (['only' => $only, 'exclude' => $exclude] as $field => $filter) {
            foreach (ItemFilter::unknownDatabases($restored, $filter) as $key => $names) {
                throw new \RuntimeException("The restore filter's {$field}.{$key} names a database the backup does not hold: ".implode(', ', $names));
            }
        }

        return $selectedItems;
    }

    /**
     * @param  Collection<int, BackupItem>  $selectedItems
     */
    private function restoreWhileStopped(Collection $selectedItems, BackupStorage $storage, string $stagingDir): void
    {
        $stagedPaths = $this->download($selectedItems->concat($this->accountStateItems($selectedItems)), $storage, $stagingDir);
        $this->copy?->checkStaged($selectedItems, $stagedPaths);
        $this->copy?->assertFitsDiskLimit($selectedItems, $stagedPaths);
        $this->assertFitsInodeLimit($selectedItems, $stagedPaths, true);

        $filesItem = $this->findItemByType($selectedItems, 'files');
        if ($filesItem !== null) {
            $this->step('Putting the project files back');
            $this->swapInProjectArchive($stagedPaths[$filesItem->id]);
            $this->restoreAccountState($stagedPaths);
        }

        $restoredVolumes = $this->restoreComponents($selectedItems, $stagedPaths, $stagingDir, $filesItem !== null);

        $this->discardVolumesAside($restoredVolumes);
        if ($filesItem !== null && ! $this->keepsAside()) {
            $this->content->files->discardAside(self::PROJECT_PRE_RESTORE);
        }
        if ($this->accountConfigReplaced) {
            $this->content->config->discardAside();
        }

        if ($this->copy === null) {
            $this->appStarted = $this->stack->willStart();
            $this->stack->start();
        }
    }

    /**
     * The account config and the manifest of a backup restored in place with its files; none for a copy, whose caller
     * brings the config into the new account, or when the files are left out of the restore.
     *
     * @param  Collection<int, BackupItem>  $selectedItems
     * @return Collection<int, BackupItem>
     */
    private function accountStateItems(Collection $selectedItems): Collection
    {
        if ($this->copy !== null || $this->findItemByType($selectedItems, 'files') === null) {
            return new Collection;
        }

        return (new Collection([$this->record->accountConfigItem(), $this->record->manifestItem()]))->filter()->values();
    }

    /**
     * ~/.panelalpha as the backup holds it, in place of the account's own, then both it and ~/project made to agree with
     * the project's record; a failure puts the directory and the files back.
     *
     * @param  array<int, string>  $stagedPaths
     */
    private function restoreAccountState(array $stagedPaths): void
    {
        if ($this->copy !== null) {
            return;
        }
        $config = $this->record->accountConfigItem();
        $manifest = $this->record->manifestItem();

        try {
            if ($config !== null) {
                $this->accountConfigReplaced = true;
                $this->content->config->restoreInPlace($stagedPaths[$config->id], $this->content->files);
            }
            (new RestoredInPlace($this->project))->agreeWithRecord($manifest === null ? null : $stagedPaths[$manifest->id]);
        } catch (Throwable $e) {
            $this->rollBackAccountConfig();
            $this->rollBackProjectFiles(' after account config restore error');

            throw $this->restoreFailure($e);
        }
    }

    private function rollBackAccountConfig(): void
    {
        if (! $this->accountConfigReplaced) {
            return;
        }
        $this->attemptRollback(fn () => $this->content->config->rollBack());
        $this->accountConfigReplaced = false;
    }

    private function swapInProjectArchive(string $archivePath): void
    {
        $this->content->files->extract($archivePath, self::PROJECT_INCOMING);

        try {
            $this->content->files->swap(self::PROJECT_INCOMING, self::PROJECT_PRE_RESTORE);
        } catch (Throwable $e) {
            $this->rollBackProjectFiles('');

            throw new \RuntimeException('Project swap failed: '.$e->getMessage());
        }
    }

    /**
     * Restore the selected volumes and databases; on the first failure undo every component restored so far.
     *
     * @param  Collection<int, BackupItem>  $selectedItems
     * @param  array<int, string>  $stagedPaths
     * @return list<string> the docker names of the volumes restored, each holding what it replaced aside
     */
    private function restoreComponents(
        Collection $selectedItems,
        array $stagedPaths,
        string $stagingDir,
        bool $filesSwapped,
    ): array {
        $restoredVolumes = [];
        $databases = $this->startDatabaseRestore($stagingDir);
        $pgsqlDatabases = $this->startPgsqlRestore($stagingDir);

        try {
            foreach ($selectedItems as $item) {
                $type = $item->details['type'] ?? null;
                $name = (string) ($item->details['name'] ?? '');
                if ($type === 'volume') {
                    $restoredVolumes[] = $this->restoreVolumeItem($item, $stagedPaths[$item->id]);
                } elseif ($type === self::MYSQL) {
                    $this->restoreMysqlDatabaseItem($databases, $this->renamedDatabase($name) ?? $name, $stagedPaths[$item->id]);
                } elseif ($type === self::PGSQL) {
                    $this->restorePgsqlDatabaseItem($pgsqlDatabases, $name, $stagedPaths[$item->id]);
                }
            }
        } catch (Throwable $e) {
            $this->rollBackComponents($restoredVolumes, [$databases, $pgsqlDatabases], $filesSwapped);

            throw $this->restoreFailure($e);
        }

        return $restoredVolumes;
    }

    /** @param  list<string>  $dockerNames */
    private function discardVolumesAside(array $dockerNames): void
    {
        foreach ($dockerNames as $dockerName) {
            $this->content->volumes->discardAside($dockerName, $this->volumeRun);
        }
    }

    /** A copy loads each dump under the new project's prefix, with the source's names rewritten out of it. */
    private function restoreDatabaseItem(DatabaseRestore $databases, string $name, string $sqlGzPath): void
    {
        $this->step("Restoring the database {$name}");
        if ($this->copy === null) {
            $databases->restore($name, $sqlGzPath);

            return;
        }

        $target = $this->copy->databaseName($name);
        $this->content->databases->ensureRow($target);
        $databases->restoreBehindDump(
            $target,
            fn () => $this->content->databases->restoreCopy($name, $target, $sqlGzPath),
        );
    }

    /** A copy never carries one: {@see PgsqlNotCarried} refuses a backup holding PostgreSQL databases first. */
    private function restorePgsqlDatabaseItem(DatabaseRestore $databases, string $name, string $sqlGzPath): void
    {
        if ($this->copy !== null) {
            throw new \RuntimeException("PostgreSQL database '{$name}' cannot be restored into another project.");
        }

        $this->step("Restoring the PostgreSQL database {$name}");
        $this->content->pgsqlDatabases->ensureRow($name);
        $databases->restore($name, $sqlGzPath);
    }

    private function restoreFailure(Throwable $e): \RuntimeException
    {
        if ($this->rollbackFailed()) {
            return new \RuntimeException(
                'Restore failed and rollback was incomplete: '.$e->getMessage(),
            );
        }

        return new \RuntimeException('Restore failed: '.$e->getMessage());
    }

    /** @return string the volume's docker name */
    private function restoreVolumeItem(BackupItem $item, string $archivePath): string
    {
        $volumes = $this->content->volumes;
        $dockerName = (string) ($item->details['docker_name'] ?? '');
        $this->step('Restoring the volume '.(string) ($item->details['name'] ?? $dockerName));
        $volumes->ensure($dockerName);
        try {
            $volumes->restore($dockerName, $archivePath, $this->volumeRun);
        } catch (Throwable $e) {
            $this->attemptRollback(fn () => $volumes->rollback($dockerName, $this->volumeRun));

            throw new \RuntimeException("Volume {$dockerName} could not be restored: ".$e->getMessage(), 0, $e);
        }

        return $dockerName;
    }

    /**
     * @param  list<string>  $restoredVolumes
     * @param  list<DatabaseRestore>  $databases
     */
    private function rollBackComponents(array $restoredVolumes, array $databases, bool $filesSwapped): void
    {
        foreach (array_reverse($restoredVolumes) as $dockerName) {
            $this->attemptRollback(fn () => $this->content->volumes->rollback($dockerName, $this->volumeRun));
        }

        foreach ($databases as $restore) {
            $restore->rollBack();
        }
        $this->rollBackAccountConfig();

        if ($filesSwapped) {
            $this->rollBackProjectFiles(' after component restore error');
        }
    }

    /**
     * A copy's new account has never run, so there is no stack to stop or start again.
     *
     * @param  callable(string): void  $work
     */
    private function withStackStopped(int $backupId, callable $work): void
    {
        if ($this->copy === null) {
            (new StoppedStack($this->project, $this->stack, $this->staging))->run(
                $backupId,
                $work,
                fn (): bool => ! $this->rollbackFailed(),
            );

            return;
        }

        $stagingDir = $this->staging->path($this->project->username(), $backupId);
        try {
            $this->staging->ensure($stagingDir);
            $work($stagingDir);
        } finally {
            $this->staging->clean($stagingDir);
        }
    }

    /**
     * A copy's progress belongs to the new project; the backup it was made from records nothing. The error is kept
     * short: every backup list and the task carry it, and a tool's raw output can run to megabytes.
     */
    private function saveStatus(string $status, ?string $error = null): void
    {
        if ($error !== null) {
            $error = mb_strimwidth($error, 0, self::ERROR_CHARS, '...');
        }
        if ($this->copy !== null) {
            $this->copy->saveStatus($status, $error);

            return;
        }

        $this->record->saveRestoreStatus($status, $error);
    }

    private function startDatabaseRestore(string $stagingDir): DatabaseRestore
    {
        return $this->databaseRestore = new DatabaseRestore($this->content->databases, $stagingDir);
    }

    private function startPgsqlRestore(string $stagingDir): DatabaseRestore
    {
        return $this->pgsqlRestore = new DatabaseRestore($this->content->pgsqlDatabases, $stagingDir, 'pre-restore-pgsql-');
    }

    private function rollbackFailed(): bool
    {
        return $this->rollbackStepFailed
            || ($this->databaseRestore?->undoFailed() ?? false)
            || ($this->pgsqlRestore?->undoFailed() ?? false);
    }

    /** Run one rollback step; a failure is recorded, not thrown. */
    private function attemptRollback(callable $step): void
    {
        try {
            $step();
        } catch (Throwable) {
            $this->rollbackStepFailed = true;
        }
    }

    /** Put the pre-restore ~/project back; a failure is fatal, since the live content is then only in the aside. */
    private function rollBackProjectFiles(string $context): void
    {
        try {
            $this->content->files->rollback(self::PROJECT_PRE_RESTORE);
        } catch (Throwable $rollbackError) {
            $this->rollbackStepFailed = true;
            throw new \RuntimeException(
                'Project rollback failed'.$context.'; live content may be in '.self::PROJECT_PRE_RESTORE.': '.$rollbackError->getMessage(),
            );
        }
    }

    /**
     * Root unpacks a restore that replaces the files, so the account's inode quota does not stop it; one that keeps the
     * files there now is unpacked by the account, whose quota does.
     *
     * @param  Collection<int, BackupItem>  $items
     * @param  array<int, string>  $stagedPaths
     */
    private function assertFitsInodeLimit(Collection $items, array $stagedPaths, bool $replacesFiles): void
    {
        if ($this->copy !== null) {
            $this->copy->assertFitsInodeLimit($items, $stagedPaths);

            return;
        }
        if ($replacesFiles) {
            (new InodeLimit($this->project))->assertFits(
                $items,
                $stagedPaths,
                "the project's",
                'Raise the inode limit first, or restore only the databases.',
            );
        }
    }

    /**
     * @param  Collection<int, BackupItem>  $items
     */
    private function findItemByType(Collection $items, string $type): ?BackupItem
    {
        foreach ($items as $item) {
            if (($item->details['type'] ?? null) === $type) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, BackupItem>  $items
     */
    private function sumSelectedBytes(Collection $items): int
    {
        return (int) $items->sum('size_bytes');
    }

    private function step(string $line): void
    {
        if ($this->step !== null) {
            ($this->step)($line);
        }
    }

    /** @param  Collection<int, BackupItem>  $selectedItems */
    private function announce(Collection $selectedItems): void
    {
        $names = $selectedItems->map(static fn (BackupItem $item): string => (string) ($item->details['type'] ?? '') === 'files'
            ? 'files'
            : (string) ($item->details['name'] ?? $item->details['type'] ?? 'item'))->all();
        $this->step("Restoring backup {$this->record->id}: ".count($names).' item(s), '
            .TaskStep::bytes($this->sumSelectedBytes($selectedItems)).' ('.implode(', ', $names).')');
    }

    /**
     * Each item is checked against the checksum the manifest lists before anything is put back.
     *
     * @param  Collection<int, BackupItem>  $items
     * @return array<int, string>
     */
    private function download(Collection $items, BackupStorage $storage, string $stagingDir): array
    {
        $this->step('Downloading '.$items->count().' item(s), '.TaskStep::bytes($this->sumSelectedBytes($items)).', and checking each checksum');
        $staged = $this->transfer->download($items, $storage, $stagingDir);
        $this->step('Downloaded; every checksum matches');

        return $staged;
    }
}
