<?php

namespace Tests\Integration\System\Project\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Support\JobDeadline;
use App\System\Project as ProjectAggregate;
use App\System\Project\Backup;
use App\System\Project\Backup\AccountConfig;
use App\System\Project\Backup\AppStack;
use App\System\Project\Backup\HomeFiles;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\Project\Backup\ProjectContent;
use App\System\Project\Backup\ProjectDatabases;
use App\System\Project\Backup\ProjectFiles;
use App\System\Project\Backup\ProjectPgsqlDatabases;
use App\System\Project\Backup\ProjectVolumes;
use App\System\Services\Mysql\ImportAccount;
use Tests\Support\FixedManifestKeys;

/**
 * Test subclass whose stack, content and storage are doubles recording one shared call list.
 */
final class BackupDouble extends Backup
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<string> the run each volume restore, rollback and discard was given */
    public array $volumeRuns = [];

    /** @var list<?int> the timeout each restoreDatabase() call was given, null = the step window */
    public array $databaseRestoreTimeouts = [];

    /** @var array<string, string> database name => the dump that was loaded into it */
    public array $restoredDumps = [];

    /** @var array<string, array{from: string, account: string}> a copied database => the account it was loaded as */
    public array $copiedDatabases = [];

    /** The SQL of every MySQL dump; null = a stub that is no SQL. */
    public ?string $dumpContents = null;

    public bool $restoreAccountConfigThrows = false;

    /** @var list<string>|null the MySQL databases the project has a row for; null = every one asked about */
    public ?array $databaseRows = null;

    /** @var list<string> what the files archive's tar warned about, as a live site's writes make it */
    public array $tarWarnings = [];

    /** Called while the files are captured, with the stack stopped. */
    public mixed $onCapture = null;

    /** Called once a home swap has put the backup's files in place. */
    public mixed $onHomeRestored = null;

    /** Whether the stack ran anything for a stop to stop. */
    public bool $stackRuns = true;

    /** What the home and project archives unpack to, gzipped as tar writes them; null = a stub that is no gzip. */
    public ?string $filesContents = null;

    /** What each volume archive unpacks to, gzipped; null = a stub that is no gzip. */
    public ?string $volumeContents = null;

    /** The docker name of the one volume whose restore fails, beside $restoreVolumeThrows failing them all. */
    public ?string $failingVolume = null;

    /** Whether the stack had nothing running to stop, as an app stopped on request has. */
    public bool $appWasNotRunning = false;

    /** @var list<string> the volume tar containers the account's daemon still runs, as the worker of a dead run leaves them */
    public array $runningVolumeContainers = [];

    /** @var list<string> the volumes a still running restore container set aside after the rollback had put them back */
    public array $volumesLeftAside = [];

    /** Whether a still running backup container wrote its archive into the scratch after the scratch was removed. */
    public bool $scratchLeftBehind = false;

    private ProjectContent $contentDouble;

    private AppStack $stackDouble;

    private ProjectAggregate $projectDouble;

    public function __construct(
        ProjectAggregate $project,
        BackupRecord $record,
        private readonly ?BackupStorage $storageDouble = null,
        /** @var list<array{name: string, docker_name: string}> */
        private array $volumes = [['name' => 'dbdata', 'docker_name' => 'proj_dbdata']],
        /** @var list<string> */
        private array $databases = ['alice_app'],
        private bool $composeStartThrows = false,
        private bool $swapProjectThrows = false,
        private bool $rollbackProjectThrows = false,
        private bool $restoreVolumeThrows = false,
        /** Called from composeStop(), to observe state during the stopped window. */
        private mixed $onComposeStop = null,
        private bool $swapHomeThrows = false,
        private bool $mergeIntoHomeThrows = false,
        private bool $restoreDatabaseThrows = false,
        private ?JobDeadline $deadline = null,
        public bool $hasAccountConfig = true,
        /** @var list<string> */
        private array $pgsqlDatabases = [],
    ) {
        parent::__construct($project, $record, $deadline);
        $this->projectDouble = $project;

        $doubleDeadline = $deadline ?? JobDeadline::startingNow();
        $this->stackDouble = $this->stackDoubleFor($project);
        $this->contentDouble = new ProjectContent(
            $this->filesDoubleFor($project, $doubleDeadline),
            $this->homeDoubleFor($project, $doubleDeadline),
            $this->volumesDoubleFor($project, $doubleDeadline),
            $this->databasesDoubleFor($project, $doubleDeadline),
            $this->configDoubleFor($project, $doubleDeadline),
            $this->pgsqlDatabasesDoubleFor($project, $doubleDeadline),
        );
    }

    protected function resolveStorage(BackupContainer $container): BackupStorage
    {
        return $this->storageDouble ?? parent::resolveStorage($container);
    }

    public function content(): ProjectContent
    {
        return $this->contentDouble;
    }

    public function stack(): AppStack
    {
        return $this->stackDouble;
    }

    /** No section reaches MySQL, pure-ftpd or the crontab here; the manifest still lists the items. */
    protected function manifest(): BackupManifest
    {
        return new BackupManifest($this->projectDouble, $this->model(), [], null, new FixedManifestKeys);
    }

    /** @return list<string> */
    public function tarAccountConfig(string $dest): array
    {
        $this->calls[] = 'tarAccountConfig';
        $this->writeStubFile($dest);

        return [];
    }

    public function restoreAccountConfigInPlace(string $archivePath): void
    {
        $this->calls[] = 'restoreAccountConfigInPlace:'.basename($archivePath);
        if ($this->restoreAccountConfigThrows) {
            throw new \RuntimeException('account config restore failed');
        }
    }

    public function rollbackAccountConfig(): void
    {
        $this->calls[] = 'rollbackAccountConfig';
    }

    public function discardAccountConfigAside(): void
    {
        $this->calls[] = 'discardAccountConfigAside';
    }

    public function composeStop(): void
    {
        $this->calls[] = 'composeStop';
        if (is_callable($this->onComposeStop)) {
            ($this->onComposeStop)();
        }
    }

    public function composeStart(): void
    {
        $this->calls[] = 'composeStart';
        if ($this->composeStartThrows) {
            throw new \RuntimeException('compose start failed');
        }
    }

    public function composeStartIfLeftStopped(): void
    {
        $this->calls[] = 'composeStartIfLeftStopped';
    }

    /** @return list<array{name: string, docker_name: string}> */
    public function namedVolumes(): array
    {
        return $this->volumes;
    }

    public function tarVolume(string $dockerName, string $dest): void
    {
        $this->calls[] = 'tarVolume';
        if ($this->volumeContents === null) {
            $this->writeStubFile($dest);

            return;
        }
        file_put_contents($dest, (string) gzencode($this->volumeContents, 9));
    }

    public function ensureVolume(string $dockerName): void
    {
        $this->calls[] = 'ensureVolume:' . $dockerName;
    }

    public function restoreVolume(string $dockerName, string $archivePath, string $run = ''): void
    {
        $this->calls[] = 'restoreVolume:' . $dockerName;
        $this->volumeRuns[] = $run;
        if (in_array($dockerName, $this->volumesLeftAside, true)) {
            throw new \RuntimeException('leftover .panelalpha-aside exists; refusing to overwrite');
        }
        if ($this->restoreVolumeThrows || $dockerName === $this->failingVolume) {
            throw new \RuntimeException('volume restore failed');
        }
    }

    public function rollbackVolume(string $dockerName, string $run = ''): void
    {
        $this->calls[] = 'rollbackVolume:' . $dockerName;
        $this->volumeRuns[] = $run;
        if ($this->runningVolumeContainers !== []) {
            $this->volumesLeftAside[] = $dockerName;
        }
    }

    public function stopVolumeContainers(): void
    {
        foreach ($this->runningVolumeContainers as $container) {
            $this->calls[] = 'stopVolumeContainer:' . $container;
        }
        $this->runningVolumeContainers = [];
    }

    public function discardVolumeScratch(): void
    {
        $this->calls[] = 'discardVolumeScratch';
        if ($this->runningVolumeContainers !== []) {
            $this->scratchLeftBehind = true;
        }
    }

    public function discardVolumeAside(string $dockerName, string $run = ''): void
    {
        $this->calls[] = 'discardVolumeAside:' . $dockerName;
        $this->volumeRuns[] = $run;
    }

    /** @return list<string> */
    public function databaseNames(): array
    {
        return $this->databases;
    }

    public function dumpDatabase(string $name, string $dest): void
    {
        $this->calls[] = 'dumpDatabase';
        $this->writeStubFile($dest);
        if ($this->dumpContents !== null) {
            file_put_contents($dest, (string) gzencode($this->dumpContents));
        }
    }

    public function restoreDatabase(string $name, string $sqlGzPath, ?int $timeout = null): void
    {
        $this->calls[] = 'restoreDatabase:' . $name;
        $this->databaseRestoreTimeouts[] = $timeout;
        $this->restoredDumps[$name] = $sqlGzPath;
        if ($this->restoreDatabaseThrows) {
            $this->restoreDatabaseThrows = false;
            throw new \RuntimeException('database restore failed');
        }
    }

    public function restoreCopiedDatabase(string $sourceName, string $name, string $sqlGzPath, ImportAccount $account): void
    {
        $this->copiedDatabases[$name] = ['from' => $sourceName, 'account' => $account->user];
        $this->restoreDatabase($name, $sqlGzPath);
    }

    /** @return list<string> */
    public function pgsqlDatabaseNames(): array
    {
        return $this->pgsqlDatabases;
    }

    public function dumpPgsqlDatabase(string $name, string $dest): void
    {
        $this->calls[] = 'dumpPgsqlDatabase:' . $name;
        $this->writeStubFile($dest);
    }

    public function restorePgsqlDatabase(string $name, string $sqlGzPath): void
    {
        $this->calls[] = 'restorePgsqlDatabase:' . $name;
        $this->restoredDumps['pgsql:' . $name] = $sqlGzPath;
    }

    /** @return list<string> */
    public function tarProject(string $dest): array
    {
        $this->calls[] = 'tarProject';
        if (is_callable($this->onCapture)) {
            ($this->onCapture)();
        }
        $this->writeFilesArchive($dest);

        return $this->tarWarnings;
    }

    /** @return list<string> */
    public function tarHome(string $dest): array
    {
        $this->calls[] = 'tarHome';
        $this->writeFilesArchive($dest);

        return $this->tarWarnings;
    }

    public function extractHomeArchive(string $archivePath, string $targetDir): void
    {
        $this->calls[] = 'extractHomeArchive:' . $targetDir;
    }

    public function mergeIntoHome(string $archivePath, string $incomingDir): void
    {
        $this->calls[] = 'mergeIntoHome:' . $incomingDir;
        if ($this->mergeIntoHomeThrows) {
            throw new \RuntimeException('home merge failed');
        }
    }

    public function removeHomeEntry(string $entry): void
    {
        $this->calls[] = 'removeHomeEntry:' . $entry;
    }

    /** @param list<string> $skipEntries */
    /** @var list<string> the other domains' directories the last home swap was told to keep */
    public array $keptHomeEntries = [];

    public function swapHome(string $incomingDir, string $asideDir, array $skipEntries, array $keepUnlessIncoming = []): void
    {
        $this->calls[] = 'swapHome:' . $incomingDir . ':' . $asideDir;
        $this->keptHomeEntries = $keepUnlessIncoming;
        if ($this->swapHomeThrows) {
            throw new \RuntimeException('home swap failed');
        }
        if (is_callable($this->onHomeRestored)) {
            ($this->onHomeRestored)();
        }
    }

    public function removeEmptyHomeAside(string $asideDir): void
    {
        $this->calls[] = 'removeEmptyHomeAside:' . $asideDir;
    }

    public function rollbackHome(string $incomingDir, string $asideDir): void
    {
        $this->calls[] = 'rollbackHome:' . $incomingDir . ':' . $asideDir;
    }

    public function discardHomeAside(string $asideDir): void
    {
        $this->calls[] = 'discardHomeAside:' . $asideDir;
    }

    public function createDatabase(string $name): void
    {
        $this->calls[] = 'createDatabase:' . $name;
    }

    public function extractProjectArchive(string $archivePath, string $incomingDir): void
    {
        $this->calls[] = 'extractProjectArchive:' . $incomingDir;
    }

    public function swapProject(string $incomingDir, string $asideDir): void
    {
        $this->calls[] = 'swapProject:' . $incomingDir . ':' . $asideDir;
        if ($this->swapProjectThrows) {
            throw new \RuntimeException('swap failed');
        }
    }

    public function rollbackProject(string $asideDir): void
    {
        $this->calls[] = 'rollbackProject:' . $asideDir;
        if ($this->rollbackProjectThrows) {
            throw new \RuntimeException('rollback failed');
        }
    }

    public function discardProjectAside(string $asideDir): void
    {
        $this->calls[] = 'discardProjectAside:' . $asideDir;
    }

    private function writeFilesArchive(string $dest): void
    {
        if ($this->filesContents === null) {
            $this->writeStubFile($dest);

            return;
        }
        file_put_contents($dest, (string) gzencode($this->filesContents, 9));
    }

    private function writeStubFile(string $dest): void
    {
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dest, 'stub-' . basename($dest));
    }

    private function stackDoubleFor(ProjectAggregate $project): AppStack
    {
        return new class ($project, $this) extends AppStack {
            public function __construct(ProjectAggregate $project, private BackupDouble $double)
            {
                parent::__construct($project);
            }

            private bool $stopped = false;

            public function stop(): void
            {
                $this->double->composeStop();
                $this->stopped = $this->double->stackRuns;
            }

            public function start(): void
            {
                $this->double->composeStart();
                $this->stopped = false;
            }

            public function stoppedServices(): bool
            {
                return $this->stopped;
            }

            public function resume(): void
            {
                $this->double->composeStart();
                $this->stopped = false;
            }

            public function startIfLeftStopped(): void
            {
                $this->double->composeStartIfLeftStopped();
            }

            public function willStart(): bool
            {
                return ! $this->double->appWasNotRunning;
            }
        };
    }

    private function filesDoubleFor(ProjectAggregate $project, JobDeadline $deadline): ProjectFiles
    {
        return new class ($project, $deadline, $this) extends ProjectFiles {
            public function __construct(ProjectAggregate $project, JobDeadline $deadline, private BackupDouble $double)
            {
                parent::__construct($project, $deadline);
            }

            public function archive(string $dest): array
            {
                return $this->double->tarProject($dest);
            }

            public function extract(string $archivePath, string $incomingDir): void
            {
                $this->double->extractProjectArchive($archivePath, $incomingDir);
            }

            public function swap(string $incomingDir, string $asideDir): void
            {
                $this->double->swapProject($incomingDir, $asideDir);
            }

            public function rollback(string $asideDir): void
            {
                $this->double->rollbackProject($asideDir);
            }

            public function discardAside(string $asideDir): void
            {
                $this->double->discardProjectAside($asideDir);
            }
        };
    }

    private function configDoubleFor(ProjectAggregate $project, JobDeadline $deadline): AccountConfig
    {
        return new class ($project, $deadline, $this) extends AccountConfig {
            public function __construct(ProjectAggregate $project, JobDeadline $deadline, private BackupDouble $double)
            {
                parent::__construct($project, $deadline);
            }

            public function exists(): bool
            {
                return $this->double->hasAccountConfig;
            }

            public function archive(string $dest): array
            {
                return $this->double->tarAccountConfig($dest);
            }

            public function restoreInPlace(string $archivePath, ProjectFiles $files): void
            {
                $this->double->restoreAccountConfigInPlace($archivePath);
            }

            public function rollBack(): void
            {
                $this->double->rollbackAccountConfig();
            }

            public function discardAside(): void
            {
                $this->double->discardAccountConfigAside();
            }
        };
    }

    private function homeDoubleFor(ProjectAggregate $project, JobDeadline $deadline): HomeFiles
    {
        return new class ($project, $deadline, $this) extends HomeFiles {
            public function __construct(ProjectAggregate $project, JobDeadline $deadline, private BackupDouble $double)
            {
                parent::__construct($project, $deadline);
            }

            public function archive(string $dest): array
            {
                return $this->double->tarHome($dest);
            }

            public function extract(string $archivePath, string $targetDir): void
            {
                $this->double->extractHomeArchive($archivePath, $targetDir);
            }

            public function merge(string $archivePath, string $incomingDir): array
            {
                $this->double->mergeIntoHome($archivePath, $incomingDir);

                return [];
            }

            public function removeEntry(string $entry): void
            {
                $this->double->removeHomeEntry($entry);
            }

            public function removeEmptyAside(string $asideDir): void
            {
                $this->double->removeEmptyHomeAside($asideDir);
            }

            public function swap(string $incomingDir, string $asideDir, array $skipEntries, array $keepUnlessIncoming = []): void
            {
                $this->double->swapHome($incomingDir, $asideDir, $skipEntries, $keepUnlessIncoming);
            }

            public function rollback(string $incomingDir, string $asideDir): void
            {
                $this->double->rollbackHome($incomingDir, $asideDir);
            }

            public function discardAside(string $asideDir): void
            {
                $this->double->discardHomeAside($asideDir);
            }
        };
    }

    private function volumesDoubleFor(ProjectAggregate $project, JobDeadline $deadline): ProjectVolumes
    {
        return new class ($project, $deadline, $this) extends ProjectVolumes {
            public function __construct(ProjectAggregate $project, JobDeadline $deadline, private BackupDouble $double)
            {
                parent::__construct($project, $deadline);
            }

            public function names(): array
            {
                return $this->double->namedVolumes();
            }

            public function archive(string $dockerName, string $dest): void
            {
                $this->double->tarVolume($dockerName, $dest);
            }

            public function ensure(string $dockerName): void
            {
                $this->double->ensureVolume($dockerName);
            }

            public function restore(string $dockerName, string $archivePath, string $run): void
            {
                $this->double->restoreVolume($dockerName, $archivePath, $run);
            }

            public function rollback(string $dockerName, string $run): void
            {
                $this->double->rollbackVolume($dockerName, $run);
            }

            public function discardAside(string $dockerName, string $run): void
            {
                $this->double->discardVolumeAside($dockerName, $run);
            }

            public function stopLeftRuns(): void
            {
                $this->double->stopVolumeContainers();
            }

            public function discardScratch(): void
            {
                $this->double->discardVolumeScratch();
            }
        };
    }

    private function databasesDoubleFor(ProjectAggregate $project, JobDeadline $deadline): ProjectDatabases
    {
        return new class ($project, $deadline, $this) extends ProjectDatabases {
            public function __construct(ProjectAggregate $project, JobDeadline $deadline, private BackupDouble $double)
            {
                parent::__construct($project, $deadline);
            }

            public function names(): array
            {
                return $this->double->databaseNames();
            }

            public function dump(string $name, string $dest): void
            {
                $this->double->dumpDatabase($name, $dest);
            }

            public function restore(string $name, string $sqlGzPath, ?int $timeout = null): void
            {
                $this->double->restoreDatabase($name, $sqlGzPath, $timeout);
            }

            public function restoreCopy(string $sourceName, string $name, string $sqlGzPath, ImportAccount $account): void
            {
                $this->double->restoreCopiedDatabase($sourceName, $name, $sqlGzPath, $account);
            }

            public function exists(string $name): bool
            {
                return true;
            }

            public function hasRow(string $name): bool
            {
                return $this->double->databaseRows === null || in_array($name, $this->double->databaseRows, true);
            }

            public function create(string $name): void
            {
                $this->double->createDatabase($name);
            }
        };
    }

    private function pgsqlDatabasesDoubleFor(ProjectAggregate $project, JobDeadline $deadline): ProjectPgsqlDatabases
    {
        return new class ($project, $deadline, $this) extends ProjectPgsqlDatabases {
            public function __construct(ProjectAggregate $project, JobDeadline $deadline, private BackupDouble $double)
            {
                parent::__construct($project, $deadline);
            }

            public function names(): array
            {
                return $this->double->pgsqlDatabaseNames();
            }

            public function dump(string $name, string $dest): void
            {
                $this->double->dumpPgsqlDatabase($name, $dest);
            }

            public function restore(string $name, string $sqlGzPath, ?int $timeout = null): void
            {
                $this->double->restorePgsqlDatabase($name, $sqlGzPath);
            }

            public function hasRow(string $name): bool
            {
                return true;
            }
        };
    }
}
