<?php

namespace App\System\Project;

use App\Exceptions\DeployAlreadyRunningException;
use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\StoredBackupRemoval;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Task\TaskStep;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use App\System\Project\Backup\AppStack;
use App\System\Project\Backup\BackupCapture;
use App\System\Project\Backup\BackupRestore;
use App\System\Project\Backup\BackupTransfer;
use App\System\Project\Backup\ItemFilter;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\Project\Backup\ProjectContent;
use App\System\Project\Backup\RestoreCopy;
use App\System\Project\Backup\StagingDirectory;
use App\System\Project\Backup\StoppedStack;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Creates, restores and deletes one backup of a project, under the deploy lock. */
class Backup
{
    private const int CHANGED_FILES_LOGGED = 20;

    /** Joins a failed backup's error and why its uploaded objects could not be removed. */
    public const CLEANUP_FAILED = '; cleanup failed: ';

    private JobDeadline $deadline;

    private ?ProjectContent $content = null;

    private ?AppStack $stack = null;

    /** @var (\Closure(string): void)|null told each step, for the task's log */
    private ?\Closure $step = null;

    /** @var list<string> what the backup left out that the project holds */
    private array $warnings = [];

    public function __construct(
        private UserProject $project,
        private BackupRecord $record,
        ?JobDeadline $deadline = null,
        private ?RestoreCopy $copy = null,
    ) {
        $this->deadline = $deadline ?? JobDeadline::startingNow();

        if ($this->copy === null && $this->record->user_id !== $this->project->model()->id) {
            throw new \RuntimeException('Backup not found');
        }
    }

    /** A backup kept from a deleted project, to {@see restore()} into $target as {@see restoreInto()} does. */
    public static function keptFor(UserProject $target, BackupRecord $record, string $sourcePrefix): self
    {
        if ($record->user_id !== null) {
            throw new \RuntimeException('Backup not found');
        }

        return new self($target, $record, copy: new RestoreCopy($sourcePrefix, $target));
    }

    /**
     * A template's items, read through a record that is never saved, to {@see restore()} into $target.
     *
     * @param  \Closure(BackupItem, string): void  $checkStaged
     * @param  (\Closure(Throwable): void)|null  $failed
     */
    public static function templateFor(UserProject $target, BackupRecord $record, string $sourcePrefix, \Closure $checkStaged, bool $keepAside = false, ?\Closure $failed = null): self
    {
        if ($record->exists) {
            throw new \RuntimeException('Backup not found');
        }

        return new self($target, $record, copy: new RestoreCopy($sourcePrefix, $target, $checkStaged, $keepAside, $failed));
    }

    /**
     * Each step of a backup or a restore is told to $step as a line: what is done now, sizes, what was left out.
     *
     * @param  \Closure(string): void  $step
     */
    public function reportingSteps(\Closure $step): self
    {
        $this->step = $step;

        return $this;
    }

    private function step(string $line): void
    {
        if ($this->step !== null) {
            ($this->step)($line);
        }
    }

    public function model(): BackupRecord
    {
        return $this->record;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Capture ~/project, the named volumes and the databases with the stack stopped, then upload them.
     * The deploy lock keeps a rebuild, a push or a git action off the stopped stack; a running deploy refuses the backup,
     * and a read-only store refuses it before the stack is touched.
     */
    public function run(): void
    {
        $record = $this->record;
        $container = $this->requireContainer();
        $container->assertWritable("backup {$record->id} of '{$record->username}' was not taken");
        $storage = null;

        $lock = DeployLock::acquireFor($this->project->username(), DeployLock::HOLDER_BACKUP);

        try {
            $storage = $this->resolveStorage($container);
            $this->assertHoldsSomething();
            $this->assertRoomForBackup();

            $record->saveBackupStatus('running');
            $this->step("Backing up '{$record->username}' to the backup container '{$container->name}' ({$container->driver})");

            if ($this->project->runsInDind()) {
                $this->warnAboutAnonymousVolumes();
                $this->step('Stopping the app, so its files, volumes and databases are captured as one');
                $this->stoppedStack()->run(
                    $record->id,
                    fn (string $stagingDir) => $this->captureAndUpload($stagingDir, $container, $storage),
                );
            } else {
                $this->captureClassicAndUpload($container, $storage);
            }

            $record->saveBackupStatus('completed');
        } catch (Throwable $e) {
            if ($record->appStopped()) {
                $record->saveAppStopped(false);
            }
            $this->markBackupFailed($container, $storage, $e);
        } finally {
            $lock->release();
        }
    }

    /** run() for a caller that prepared the row itself: a backup the deploy lock refuses never started, so its row goes. */
    public function runOrDiscard(): void
    {
        try {
            $this->run();
        } catch (DeployAlreadyRunningException $e) {
            $this->record->delete();

            throw $e;
        }
    }

    /**
     * A backup whose worker died, by a restart or a kill, never reached the failure handling of {@see run()}: what it
     * had uploaded is removed and the row failed as run() fails one, so a failed backup keeps no objects and no size.
     * Its staging copy goes and a container project's app is started again, as run() would have done.
     * While another process holds the account's lock, as a backup still running would, only the row is failed.
     */
    public function failInterrupted(string $error): void
    {
        try {
            $lock = DeployLock::acquireFor($this->project->username(), DeployLock::HOLDER_BACKUP);
        } catch (DeployAlreadyRunningException) {
            $this->recordFailed($error);

            return;
        }
        $this->startAppLeftStopped();

        if ($this->record->backupStatus() === 'running') {
            $error .= $this->settleDeadRun(restore: false);
        }
        try {
            $container = $this->requireContainer();
            $storage = $this->resolveStorage($container);
        } catch (Throwable $e) {
            $lock->release();
            $this->record->setCleanupStatus(BackupRecord::CLEANUP_PENDING);
            $this->recordFailed($error.self::CLEANUP_FAILED.$e->getMessage());

            return;
        }

        try {
            $this->markBackupFailed($container, $storage, new \RuntimeException($error));
        } finally {
            $lock->release();
        }
    }

    /**
     * A restore whose worker died never reached the rollback of {@see restore()}. A container project's ~/project,
     * ~/.panelalpha and volumes get back what the run set aside, so the next restore finds no aside to refuse on, and
     * the app is started again; databases keep what the run had loaded, as a classic project's do. While another
     * process holds the account's lock, as a restore still running would, only the row is failed.
     */
    public function failInterruptedRestore(string $error): void
    {
        try {
            $lock = DeployLock::acquireFor($this->project->username(), DeployLock::HOLDER_RESTORE);
        } catch (DeployAlreadyRunningException) {
            $this->record->saveRestoreStatus('failed', $error);

            return;
        }

        try {
            if ($this->record->restoreStatus() === 'running') {
                $error .= $this->settleDeadRun(restore: true);
            }
        } finally {
            $lock->release();
        }
        $this->record->saveRestoreStatus('failed', $error);
    }

    /**
     * Stops the volume archive containers a dead run left running, removes its staging copy and the volume archive copies
     * in the account's home, and starts the app it stopped; for a restore, first puts back what it set aside, and leaves
     * the app stopped when that fails, as a restore whose rollback fails does.
     *
     * @return string what could not be done, to add to the run's error; empty when everything was
     */
    private function settleDeadRun(bool $restore): string
    {
        $staging = $this->staging();
        try {
            $staging->clean($staging->path($this->project->username(), $this->record->id));
        } catch (Throwable $e) {
            Log::warning('The staging copy of an interrupted backup or restore could not be removed', [
                'backup_id' => $this->record->id,
                'error' => $e->getMessage(),
            ]);
        }
        if (! $this->project->runsInDind()) {
            return '';
        }
        try {
            $this->content()->volumes->stopLeftRuns();
        } catch (Throwable $e) {
            Log::warning('The volume archive containers of an interrupted backup or restore could not be stopped', [
                'backup_id' => $this->record->id,
                'error' => $e->getMessage(),
            ]);
        }
        try {
            $this->content()->volumes->discardScratch();
        } catch (Throwable $e) {
            Log::warning('The volume archive copies of an interrupted backup or restore could not be removed', [
                'backup_id' => $this->record->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($restore) {
            try {
                $this->putBackWhatTheRestoreSetAside();
            } catch (Throwable $e) {
                return '; what the restore set aside could not all be put back, so the app stays stopped: '.$e->getMessage();
            }
        }
        try {
            $this->stack()->startIfLeftStopped();
        } catch (Throwable $e) {
            return '; the app could not be started again: '.$e->getMessage();
        }

        return '';
    }

    /** In the order a failed restore rolls back; each step is a no-op when the run never set that item aside. */
    private function putBackWhatTheRestoreSetAside(): void
    {
        $this->record->loadMissing('items');
        $content = $this->content();
        foreach ($this->record->items as $item) {
            $volume = (string) ($item->details['docker_name'] ?? '');
            if (($item->details['type'] ?? null) === 'volume' && $volume !== '') {
                $content->volumes->rollback($volume);
            }
        }
        $content->config->rollBack();
        $content->files->rollback(BackupRestore::PROJECT_PRE_RESTORE);
    }

    private function recordFailed(string $error): void
    {
        $this->record->setBackupStatus('failed');
        $this->record->error = $error;
        $this->record->save();
    }

    /**
     * Restore the whole backup into $target, an account of its own, and leave the project that owns
     * the backup and its backups untouched. Databases are restored under $target's prefix.
     */
    public function restoreInto(UserProject $target): void
    {
        $source = $this->project;
        $this->copy = new RestoreCopy($source->model()->getMysqlPrefix(), $target);
        $this->aimAt($target);

        try {
            $this->restore();
        } finally {
            $this->copy = null;
            $this->aimAt($source);
        }
    }

    /**
     * Holds the deploy lock as run() does, so no rebuild lands between the two moves of ProjectFiles::swap().
     *
     * @return list<string> the directories a restore that kept existing files left as they were, as the account does
     *                      not own them
     */
    public function restore(array $only = [], array $exclude = [], bool $deleteExistingFiles = true): array
    {
        $this->record->loadMissing(['container', 'items']);
        if ($this->record->backupStatus() !== 'completed' || ! $this->record->items->contains(static fn (BackupItem $item): bool => $item->isRestored())) {
            throw new \RuntimeException('Backup is not complete');
        }

        if (ItemFilter::isNonEmpty($only) && ItemFilter::isNonEmpty($exclude)) {
            throw new \RuntimeException('Cannot combine include and exclude');
        }

        $lock = DeployLock::acquireFor($this->project->username(), DeployLock::HOLDER_RESTORE);

        try {
            $this->recordRestoreStart($only, $exclude, $deleteExistingFiles);

            $restorer = $this->restorer();
            if ($this->project->runsInDind()) {
                $restorer->restoreDind($only, $exclude, $deleteExistingFiles);
            } else {
                $restorer->restoreClassic($only, $exclude, $deleteExistingFiles);
            }

            return $restorer->skippedPaths();
        } finally {
            $lock->release();
        }
    }

    /** {@see StoredBackupRemoval}: a store that refuses keeps the row, marked failed with the reason. */
    public function delete(): void
    {
        (new StoredBackupRemoval($this->resolveStorage(...)))->remove($this->record);
    }

    protected function resolveStorage(BackupContainer $container): BackupStorage
    {
        return $container->storage();
    }

    protected function manifest(): BackupManifest
    {
        return BackupManifest::of($this->project, $this->record);
    }

    protected function content(): ProjectContent
    {
        return $this->content ??= ProjectContent::of($this->project, $this->deadline);
    }

    protected function stack(): AppStack
    {
        return $this->stack ??= new AppStack($this->project);
    }

    private function aimAt(UserProject $project): void
    {
        $this->project = $project;
        $this->content = null;
        $this->stack = null;
    }

    /** A copy's progress belongs to the new project; the backup it was made from records nothing. */
    private function recordRestoreStart(array $only, array $exclude, bool $deleteExistingFiles): void
    {
        if ($this->copy !== null) {
            $this->copy->saveStatus('running');

            return;
        }

        $this->record->restore_details = [
            'only' => $only,
            'exclude' => $exclude,
            'delete_existing_files' => $deleteExistingFiles,
        ];
        $this->record->saveRestoreStatus('running');
    }

    /**
     * A backup of only the databases of a project that has none (yet: a site still being installed has none) would
     * upload just its manifest and complete, offered for restore while there is nothing in it to restore.
     */
    private function assertHoldsSomething(): void
    {
        if ($this->capture()->manifest('') !== []) {
            return;
        }

        throw new \RuntimeException(
            "Nothing to back up: '{$this->record->username}' has no databases or volumes, and the backup was asked for "
            .'nothing else.'
        );
    }

    private function assertRoomForBackup(): void
    {
        $this->project->system()->filesystem()->assertFreeSpace(
            $this->capture()->requiredBytes(),
        );
    }

    /** Read while the containers still run, so each warning names where the volume is mounted. */
    private function warnAboutAnonymousVolumes(): void
    {
        if (! $this->record->includeDatabases()) {
            return;
        }
        try {
            $this->warnings = $this->project->anonymousVolumeWarnings('backed up');
        } catch (Throwable $e) {
            Log::warning('Could not look for anonymous volumes before a backup', [
                'backup_id' => $this->record->id,
                'exception' => $e->getMessage(),
            ]);

            return;
        }
        foreach ($this->warnings as $warning) {
            $this->step('Warning: '.$warning);
        }
    }

    /** Called with the stack stopped; the upload runs once it is started again. */
    private function captureAndUpload(string $stagingDir, BackupContainer $container, BackupStorage $storage): void
    {
        if ($this->stack()->stoppedServices()) {
            $this->record->saveAppStopped(true);
        }
        $this->captureTo($stagingDir);
        $this->step($this->stack()->willStart() ? 'Starting the app again' : 'The app was not running, so it stays stopped');
        $this->stoppedStack()->tryStart($this->record->id);
        if ($this->record->appStopped()) {
            $this->record->saveAppStopped(false);
        }
        $this->upload($stagingDir, $container, $storage);
    }

    /** Nothing else starts the app a dead worker stopped for the capture; one stopped on purpose stays down. */
    private function startAppLeftStopped(): void
    {
        if (! $this->record->appStopped()) {
            return;
        }
        $user = $this->project->model()->fresh();
        if ($user !== null && ! $user->isSuspended() && ! $user->isAppStoppedByRequest()) {
            try {
                $this->stack()->resume();
            } catch (Throwable $e) {
                Log::warning('Could not start the app a backup left stopped', [
                    'username' => $this->project->username(),
                    'backup_id' => $this->record->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }
        $this->record->saveAppStopped(false);
    }

    private function captureClassicAndUpload(BackupContainer $container, BackupStorage $storage): void
    {
        $staging = $this->staging();
        $stagingDir = $staging->path($this->record->username, $this->record->id);
        $staging->ensure($stagingDir);

        try {
            $this->captureTo($stagingDir);
            $this->upload($stagingDir, $container, $storage);
        } finally {
            $staging->clean($stagingDir);
        }
    }

    private function captureTo(string $stagingDir): void
    {
        $items = $this->capture()->manifest($stagingDir);
        $this->step('Capturing '.self::itemList($items));
        $this->reportChangedFiles($this->capture()->write($stagingDir));
    }

    /**
     * Files the site wrote while tar read them are in the backup as tar read them, so the log names them; a busy
     * site's cache can change thousands of files, so the list is cut short.
     *
     * @param  list<string>  $warnings
     */
    private function reportChangedFiles(array $warnings): void
    {
        if ($warnings === []) {
            return;
        }
        Log::warning('Backup archived files that changed while they were read', [
            'backup_id' => $this->record->id,
            'username' => $this->record->username,
            'warnings' => array_slice($warnings, 0, self::CHANGED_FILES_LOGGED),
            'count' => count($warnings),
        ]);
        $this->step('Warning: '.count($warnings).' file(s) changed while they were archived; the backup holds them as they were read');
        foreach (array_slice($warnings, 0, self::CHANGED_FILES_LOGGED) as $warning) {
            $this->step($warning);
        }
        $more = count($warnings) - self::CHANGED_FILES_LOGGED;
        if ($more > 0) {
            $this->step("... and {$more} more");
        }
    }

    /** The items first, then the manifest that lists them with their checksums. */
    private function upload(string $stagingDir, BackupContainer $container, BackupStorage $storage): void
    {
        $transfer = $this->transfer();
        $items = $this->capture()->manifest($stagingDir);
        $bytes = 0;
        foreach ($items as $item) {
            $bytes += (int) @filesize($item['path']);
        }
        $this->step('Uploading '.count($items).' item(s), '.TaskStep::bytes($bytes).', to the backup container');
        $transfer->upload($container, $storage, $items);
        $manifest = $this->manifest();
        $transfer->upload($container, $storage, [$manifest->write($stagingDir)]);
        $this->record->recordManifestEncryption($manifest->sealedWith());
        $this->step('Uploaded; the manifest lists each item with its checksum');
    }

    /**
     * "the files, 2 databases (shop, blog) and 1 volume (data)".
     *
     * @param  list<array{type: string, name: string}>  $items
     */
    private static function itemList(array $items): string
    {
        $named = [];
        foreach ($items as $item) {
            $kind = match ($item['type']) {
                'files', 'config' => 'files',
                'database', 'pgsql_database' => 'database',
                'volume' => 'volume',
                default => $item['type'],
            };
            if ($kind !== 'files') {
                $named[$kind][] = $item['name'];
            } else {
                $named['files'] = [];
            }
        }
        $parts = [];
        foreach ($named as $kind => $names) {
            $parts[] = $kind === 'files' ? 'the files' : count($names).' '.$kind.(count($names) === 1 ? '' : 's').' ('.implode(', ', $names).')';
        }

        return $parts === [] ? 'nothing' : implode(', ', $parts);
    }

    private function requireContainer(): BackupContainer
    {
        $this->record->loadMissing('container');
        $container = $this->record->container;
        if ($container === null) {
            throw new \RuntimeException('Backup container not found for record '.$this->record->id);
        }

        return $container;
    }

    private function markBackupFailed(
        BackupContainer $container,
        ?BackupStorage $storage,
        Throwable $e,
    ): void {
        $record = $this->record;
        $cleanupError = null;

        try {
            $storage?->deletePrefix(BackupTransfer::prefix($container, $record->username, $record->id));
            BackupItem::query()->where('backup_id', $record->id)->delete();
        } catch (Throwable $cleanup) {
            $cleanupError = $cleanup->getMessage();
            $record->setCleanupStatus(BackupRecord::CLEANUP_PENDING);
        }

        $record->setBackupStatus('failed');
        $record->error = $cleanupError === null
            ? $e->getMessage()
            : $e->getMessage().self::CLEANUP_FAILED.$cleanupError;
        $record->save();
    }

    private function capture(): BackupCapture
    {
        return new BackupCapture($this->project, $this->record, $this->deadline, $this->content());
    }

    private function transfer(): BackupTransfer
    {
        return new BackupTransfer($this->record, $this->deadline);
    }

    private function staging(): StagingDirectory
    {
        return new StagingDirectory($this->project);
    }

    private function stoppedStack(): StoppedStack
    {
        return new StoppedStack($this->project, $this->stack(), $this->staging());
    }

    private function restorer(): BackupRestore
    {
        return new BackupRestore(
            $this->project,
            $this->record,
            $this->deadline,
            $this->content(),
            $this->stack(),
            fn (): BackupStorage => $this->resolveStorage($this->requireContainer()),
            $this->copy,
            $this->step,
        );
    }
}
