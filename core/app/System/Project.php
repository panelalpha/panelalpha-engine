<?php

namespace App\System;

use App\Exceptions\ProblemException;
use App\Integrations\Statistics\Statistics;
use App\Integrations\Tunnels\Cloudflare;
use App\Integrations\Tunnels\PanelAlphaConnect;
use App\Jobs\RebuildDomainConfigs;
use App\Lib\Backup\KeptBackups;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Source\ArchiveImportMode;
use App\Lib\DeployHook\DeployHooks;
use App\Lib\Domains\HttpsPorts;
use App\Lib\Domains\HttpsPortsChange;
use App\Lib\HttpAcmeChallengeStore;
use App\Lib\Ip\HostIpCleanup;
use App\Lib\Ip\IpAssignLock;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\ApiAccess;
use App\Models\Backup as BackupRecord;
use App\Models\CertificateAttempt;
use App\Models\Domain as DomainModel;
use App\Models\IpAssigned;
use App\Models\ProxyRule;
use App\Models\User as ModelsUser;
use App\Support\JobDeadline;
use App\System as EngineSystem;
use App\System\Project\Backup;
use App\System\Project\Backup\AccountConfig;
use App\System\Project\Backup\AccountConfigRestore;
use App\System\Project\Cron;
use App\System\Project\Deployment\DeploymentWorkflow;
use App\System\Project\Deployment\RollBackProject;
use App\System\Project\Deployment\TemplateDeployMechanics;
use App\System\Project\Dind;
use App\System\Project\Dind\AppCredentialDelivery;
use App\System\Project\Dind\CopiedAppFiles;
use App\System\Project\Dind\CopiedFrom;
use App\System\Project\Dind\CopiedFromProject;
use App\System\Project\Dind\CopiedImages;
use App\System\Project\Dind\CopiedRunFile;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\HeldImage;
use App\System\Project\Dind\InstallProgress;
use App\System\Project\Domain as DomainProject;
use App\System\Project\FileLogins;
use App\System\Project\FileManager;
use App\System\Project\Ftp;
use App\System\Project\Git as ProjectGit;
use App\System\Project\MaintenanceMode;
use App\System\Project\Php;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\FpmRebuild;
use App\System\Project\Runtime;
use App\System\Project\Settings;
use App\System\Project\Sftp;
use App\System\Project\Snapshots;
use App\System\Project\StoredLimits;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class Project
{
    /** rsync's exit status when a file left the source while it was being copied. */
    public const int RSYNC_VANISHED_FILES = 24;

    /** The directory every home the engine makes carries, so a home left without an account is still known as its own. */
    public const string ENGINE_TRACE = '.panelalpha';

    /** Seconds the queued rebuild waits, so an Engine or proxy that is restarting is back when it runs. */
    public const int REBUILD_AFTER_DELETE_DELAY_SECONDS = 30;

    private Runtime $runtime;

    private ?DeploymentWorkflow $templateDeployment = null;

    /** setquota's own words when the last configureQuota() was refused for the limits it was given. */
    private ?string $quotaRefusal = null;

    public function __construct(
        private readonly EngineSystem $system,
        private readonly ModelsUser $model,
    ) {
        $this->runtime = self::resolveRuntime($this);
    }

    private static function resolveRuntime(self $project): Runtime
    {
        $model = $project->model();
        if ($model->hasGitProject() || $model->getTemplate() === 'dind') {
            return new Dind($project);
        }

        return new PhpHosting($project);
    }

    public function system(): EngineSystem
    {
        return $this->system;
    }

    public function model(): ModelsUser
    {
        return $this->model;
    }

    public function userModel(): ModelsUser
    {
        return $this->model;
    }

    public function username(): string
    {
        return $this->model->username;
    }

    public function kind(): string
    {
        return $this->runtime->kind();
    }

    /** A DinD runtime: the `dind` template or any git project, whatever its template. */
    public function runsInDind(): bool
    {
        return $this->runtime instanceof Dind;
    }

    public function runtime(): Runtime
    {
        return $this->runtime;
    }

    public function homeDirPath(): string
    {
        return $this->system->projectHomeDirPath($this->username());
    }

    public function projectDirPath(): string
    {
        return $this->system->projectDirPath($this->username());
    }

    public function composeFilePath(): string
    {
        return $this->runtime->composeFilePath();
    }

    public function exists(): bool
    {
        return $this->runtime->exists();
    }

    public function cron(): Cron
    {
        return new Cron($this);
    }

    public function settings(): Settings
    {
        return new Settings($this);
    }

    public function fileManager(): FileManager
    {
        return new FileManager($this);
    }

    public function php(): Php
    {
        return new Php($this);
    }

    public function ftp(): Ftp
    {
        return new Ftp($this);
    }

    public function sftp(): Sftp
    {
        return new Sftp($this);
    }

    public function fileLogins(): FileLogins
    {
        return new FileLogins($this);
    }

    public function git(?string $path = null): ProjectGit
    {
        return new ProjectGit($this, $path);
    }

    public function backup(BackupRecord $record): Backup
    {
        return new Backup($this, $record);
    }

    /** A backup kept from a deleted project whose MySQL prefix was $sourcePrefix, to be restored into this project. */
    public function keptBackup(BackupRecord $record, string $sourcePrefix): Backup
    {
        return Backup::keptFor($this, $record, $sourcePrefix);
    }

    /** The ~/.panelalpha $record holds put into this account, which a backup restore leaves out; false when it holds none. */
    public function restoreAccountConfig(BackupRecord $record): bool
    {
        $record->loadMissing(['container', 'items']);
        if ($record->container === null) {
            throw new \RuntimeException('Backup container not found for record '.$record->id);
        }

        return (new AccountConfigRestore($this, $record))->restore($record->container->storage());
    }

    /** $source's ~/.panelalpha as its account holds it now, for a backup taken before backups held it. */
    public function copyAccountConfigFrom(self $source): void
    {
        (new AccountConfig($this, JobDeadline::startingNow()))->copyFrom($source);
    }

    public function snapshots(): Snapshots
    {
        return Snapshots::of($this);
    }

    public function domain(DomainModel $domainModel): DomainProject
    {
        return new DomainProject($this, $domainModel);
    }

    public function resolvePath(string $path): string
    {
        return $this->fileManager()->resolvePath($path);
    }

    public function reloadCron(): void
    {
        $this->runtime->reloadCron();
    }

    /**
     * @param  list<string>  $args
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    public function runWpCli(array $args, ?string $service = null): array
    {
        if ($this->runtime instanceof Dind) {
            return $this->runtime->wordPressCli()->run($args, $service);
        }
        $runtime = $this->runtime;
        if (! $runtime instanceof PhpHosting) {
            throw new \RuntimeException('WP-CLI is not available for this project.');
        }
        $this->ensureWpCliHome();

        return $runtime->phpRuntime()->runWpCli($args);
    }

    public function syncPhpHandlersScripts(): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->phpRuntime()->syncPhpHandlersScripts();
        }
    }

    public function syncServices(): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->syncServices();
        }
    }

    /** @see PhpHosting::startPhpHandler() */
    public function startPhpHandler(string $phpVersion): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->startPhpHandler($phpVersion);
        }
    }

    /** @see PhpHosting::retireServices() */
    public function retireServices(): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->retireServices();
        }
    }

    /** @see PhpHosting::stopLeftoverPhpHandler() */
    public function stopLeftoverPhpHandler(string $phpVersion): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->stopLeftoverPhpHandler($phpVersion);
        }
    }

    public function reloadApache(): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->reloadApache();
        }
    }

    public function enableApacheMod(string $mod): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->enableApacheMod($mod);
        }
    }

    public function disableApacheMod(string $mod): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->disableApacheMod($mod);
        }
    }

    public function createDomainConfig(DomainModel $domain): void
    {
        $this->runtime->createDomainConfig($domain);
    }

    public function reloadWebserver(): void
    {
        $this->runtime->reloadWebserver();
    }

    public function rebuildDomain(DomainModel $domain): void
    {
        $this->runtime->rebuildDomain($domain);
    }

    public function deleteDomainConfig(string $domainName): void
    {
        $this->runtime->deleteDomainConfig($domainName);
    }

    public function provision(): void
    {
        if ($this->exists()) {
            throw new \LogicException("Project '{$this->username()}' already has an outer compose file.");
        }

        try {
            $this->createDirectories();
            $this->syncLinuxUser();
            $this->configureQuota();

            $this->runtime->materialize();
            $this->runtime->start();
            $this->runtime->awaitReady();
            $this->refreshMailSenders();

            $this->fixPermissions();
        } catch (\Throwable $failure) {
            $this->rollbackProvision($failure);
        }
    }

    public function deprovision(): void
    {
        $this->runtime->remove();
        $this->tearDownLinuxIsolation();
    }

    public function delete(): void
    {
        $this->deprovision();
    }

    /**
     * Product delete: every resource owned by this Project, including the users row.
     * Distinct from delete()/deprovision(), which tear down host isolation only.
     *
     * With $keepBackups the completed backups stay, without a project ({@see KeptBackups}); every other one goes first,
     * as without it, and one that does not go stops the delete before anything is torn down.
     *
     * @return list<int> the ids of the backups kept
     */
    public function destroy(bool $keepBackups = false): array
    {
        return $this->deleteProject($keepBackups, tearDownHosting: true);
    }

    /**
     * The project's records only, for a create refused because something on the host already held its name: the create
     * made nothing there, and what holds the name is not this project's to remove, so the host is left as it is.
     */
    public function forgetRecords(): void
    {
        $this->deleteProject(false, tearDownHosting: false);
    }

    /** @return list<int> the ids of the backups kept */
    private function deleteProject(bool $keepBackups, bool $tearDownHosting): array
    {
        $this->assertDeletable();
        $this->assertBackupsDeletable($keepBackups);
        $user = $this->model;
        $kept = $keepBackups ? KeptBackups::of($this) : null;

        $this->deleteBackups($user, $kept);
        $kept?->recordProject();
        $this->forgetProviderWebhooks($user);
        $this->tearDownCloudflare($user);
        PanelAlphaConnect::releaseProjectSites($user);
        $this->deleteProxyRules($user->username);
        $this->deleteDomains($user, $tearDownHosting);
        $this->deleteSftpLogins($user);
        if ($tearDownHosting) {
            $this->tearDownHosting();
            $this->removeMaintenancePage($user);
        }
        $this->deleteFtpLogins($user);
        $this->deleteMysqlDatabasesAndUsers($user);
        $this->deletePgsqlDatabasesAndUsers($user);
        $this->deleteOwnedRows($user);
        DeployLogger::deleteUserLogs($user->username);
        $vhostsUnloaded = $this->deleteAccountRow($user, $kept);
        if ($tearDownHosting && $vhostsUnloaded) {
            $this->removeHomeLeftByWebserver();
        }

        return $kept?->ids() ?? [];
    }

    private function deleteBackups(ModelsUser $user, ?KeptBackups $kept): void
    {
        foreach ($user->backups()->with('container')->get() as $record) {
            $backupId = $record->id;
            if ($kept !== null && $kept->holds($backupId)) {
                continue;
            }
            $this->backup($record)->delete();

            $left = BackupRecord::query()->find($backupId);
            if ($left !== null) {
                throw self::backupNotDeleted($user, $left);
            }
        }
    }

    /**
     * A store that cannot be reached keeps the backup's objects, so the project stays rather than leave them there with
     * no row that names them; the caller is told which store, and why, instead of a bare 500.
     */
    private static function backupNotDeleted(ModelsUser $user, BackupRecord $left): ProblemException
    {
        $store = $left->container->name ?? (string) $left->container_id;
        $error = rtrim(trim((string) $left->error), '.');
        $reason = $error !== '' ? ": {$error}." : '.';

        return ProblemException::conflict(
            'project',
            'backup_delete_failed',
            "Project '{$user->username}' was not deleted: its backup {$left->id} in backup container '{$store}' could "
            ."not be deleted{$reason} Make the container reachable and delete the project again.",
        );
    }

    /** The client's page HTML is client data, kept on the host past the delete otherwise; a failure is only logged. */
    private function removeMaintenancePage(ModelsUser $user): void
    {
        try {
            MaintenanceMode::removePageOfDeletedProject($user, $this->system);
        } catch (\Throwable $e) {
            Log::warning("Maintenance page removal failed for {$user->username}: ".$e->getMessage());
        }
    }

    /** Runs while the checkouts' tokens still exist; a failure is only logged. */
    private function forgetProviderWebhooks(ModelsUser $user): void
    {
        try {
            (new DeployHooks)->forgetProviderWebhooks($user);
        } catch (\Throwable $e) {
            Log::warning("Provider webhook removal failed for {$user->username}: ".$e->getMessage());
        }
    }

    /** Runs while the API token and the domains still exist; a failure is only logged. */
    private function tearDownCloudflare(ModelsUser $user): void
    {
        try {
            Cloudflare::teardownProject($user);
        } catch (\Throwable $e) {
            Log::warning(
                "Cloudflare project teardown failed for {$user->username}: ".$e->getMessage()
            );
        }
    }

    /**
     * Runs before the heavy teardown, so a failed later step cannot leave the rules
     * behind once the user row is gone (the FK cascade needs the username set).
     */
    private function deleteProxyRules(string $username): void
    {
        ProxyRule::forUser($username)->delete();
        ProxyRule::pruneOrphanUserRules();
    }

    /**
     * Without $tearDownHosting the project never ran on the host ({@see forgetRecords()}): no certificate was ordered
     * for its domains, so no challenge of theirs is there to forget, and the host is not asked.
     */
    private function deleteDomains(ModelsUser $user, bool $tearDownHosting): void
    {
        VhostLock::run(fn () => $this->deleteDomainsLocked($user, $tearDownHosting));
    }

    private function deleteDomainsLocked(ModelsUser $user, bool $tearDownHosting): void
    {
        $domainNames = $user->domains->pluck('domain')->all();
        $closesPorts = $user->domains->contains(static fn (DomainModel $domain): bool => HttpsPorts::hasExtra($domain));
        if ($tearDownHosting) {
            $this->forgetAcmeChallenges($domainNames);
        }
        $user->domains()->delete();
        CertificateAttempt::forget(...$domainNames);
        $this->system->webserver()->deleteDomainsConfigs($domainNames);
        if ($closesPorts) {
            app(HttpsPortsChange::class)->listenersChanged();
        }
        $this->forgetDomainsStatistics($domainNames);
        if (! config('env.KEEP_WEBSERVER_LOGS_FOR_DELETED_DOMAINS')) {
            $this->system->webserver()->deleteDomainsLogsDirs($domainNames);
        }
    }

    /**
     * A challenge the next project given the same name would otherwise serve as its own.
     *
     * @param  list<string>  $domainNames
     */
    private function forgetAcmeChallenges(array $domainNames): void
    {
        (new HttpAcmeChallengeStore($this->system))->deleteDomainDirs($domainNames);
    }

    /**
     * Forgets each domain's statistics so the next project given the same domain
     * starts without its traffic. A failure for one domain is logged and skipped.
     *
     * @param  list<string>  $domainNames
     */
    protected function forgetDomainsStatistics(array $domainNames): void
    {
        foreach ($domainNames as $name) {
            try {
                app(Statistics::class)->forgetDomain($name);
            } catch (\Throwable $e) {
                Log::warning("Statistics cleanup during project delete failed for {$name}: ".$e->getMessage());
            }
        }
    }

    /**
     * Not best-effort: a login left behind would open the home of the next
     * project with this name. A failure keeps the rows for a second delete.
     */
    private function deleteFtpLogins(ModelsUser $user): void
    {
        /** @var string[] $ftpAccounts */
        $ftpAccounts = $user->ftpAccounts->pluck('user')->all();
        $this->ftp()->deleteMany($ftpAccounts);
    }

    /**
     * Rebuilds the host-wide logins.conf without these rows, so none is valid for the next account given this uid and
     * home. Best-effort for a host without the sftp profile; runs before the user and home go, so no session writes in.
     */
    private function deleteSftpLogins(ModelsUser $user): void
    {
        $logins = $user->sftpAccounts()->pluck('username')->all();
        if ($logins === []) {
            return;
        }

        $this->system->sftp()->endSessions($logins);
        $user->sftpAccounts()->delete();

        try {
            $this->sftp()->rebuild();
        } catch (\Throwable $e) {
            Log::warning(
                "SFTP logins rebuild failed after deleting {$user->username}: ".$e->getMessage()
            );
        }
    }

    /**
     * Not best-effort: AppDatabase adopts an existing `<prefix>app` database,
     * so one left behind is handed to the next project with this name. The
     * phpMyAdmin sign-in account is one of the project's users on this server.
     */
    private function deleteMysqlDatabasesAndUsers(ModelsUser $user): void
    {
        /** @var string[] $mysqlDatabases */
        $mysqlDatabases = $user->mysqlDatabases->pluck('database')->all();
        /** @var string[] $mysqlUsers */
        $mysqlUsers = [
            ...$user->mysqlUsers->pluck('user')->all(),
            ...$user->mysqlSsoUsers->pluck('username')->all(),
        ];
        if ($mysqlDatabases === [] && $mysqlUsers === []) {
            return;
        }

        $mysql = $this->system->mysql();
        foreach ($mysqlDatabases as $database) {
            if ($mysql->databases()->databaseExists($database)) {
                $mysql->databases()->deleteDatabase($database);
            }
        }
        foreach ($mysqlUsers as $mysqlUser) {
            if ($mysql->users()->userExists($mysqlUser)) {
                $mysql->users()->deleteUser($mysqlUser);
            }
        }
    }

    /**
     * Not best-effort, for the reason MySQL's are not: a database or user left
     * on the shared server is handed to the next project given this prefix.
     */
    private function deletePgsqlDatabasesAndUsers(ModelsUser $user): void
    {
        /** @var list<string> $databases */
        $databases = $user->pgsqlDatabases->pluck('database')->all();
        /** @var list<string> $users */
        $users = $user->pgsqlUsers->pluck('user')->all();
        if ($databases === [] && $users === []) {
            return;
        }

        $pgsql = $this->system->pgsql();
        foreach ($users as $pgsqlUser) {
            if ($pgsql->users()->userExists($pgsqlUser)) {
                $pgsql->users()->deleteUser($pgsqlUser, $databases);
            }
        }
        foreach ($databases as $database) {
            $pgsql->databases()->deleteDatabase($database);
        }
    }

    /** The hook_deliveries rows go with deploy_hooks through the DB-level cascade. */
    private function deleteOwnedRows(ModelsUser $user): void
    {
        $user->mysqlUsers()->delete();
        $user->mysqlSsoUsers()->delete();
        $user->mysqlDatabases()->delete();
        $user->pgsqlUsers()->delete();
        $user->pgsqlDatabases()->delete();
        $user->ftpAccounts()->delete();
        $user->deployHooks()->delete();
    }

    /** A live project goes after its staging copy, never before it. */
    public function assertDeletable(): void
    {
        $user = $this->model;
        if ($user->stagingUser()->exists()) {
            throw ProblemException::conflict('project', 'staging', self::stagingRefusal($user));
        }
    }

    /** A backup the delete would remove from a read-only store stops it before anything is torn down. */
    public function assertBackupsDeletable(bool $keepBackups): void
    {
        $user = $this->model;
        foreach ($user->backups()->with(['container', 'items'])->get() as $record) {
            if (! $record instanceof BackupRecord || ($keepBackups && KeptBackups::keeps($record))) {
                continue;
            }
            $record->container?->assertWritable(
                "project '{$user->username}' was not deleted, as its backup {$record->id} there cannot be deleted"
            );
        }
    }

    private static function stagingRefusal(ModelsUser $user): string
    {
        return "Cannot delete project '{$user->username}' while staging '{$user->stagingUser->username}' exists. "
            .'Delete the staging project first.';
    }

    /**
     * The row goes before the proxy rebuild, and the rebuild is best-effort (it defers
     * the reload when sites-http is not running), so a down proxy cannot keep the row.
     * Backups kept from it are detached in the same transaction that deletes it.
     *
     * The proxy keeps routing the removed vhosts until it reloads, so a rebuild that fails here is queued again, and
     * the project's addresses stay on the host while the config may still bind them.
     * The project's own vhosts went with its domains ({@see deleteDomains()}), so the
     * other projects' are not written again.
     *
     * @return bool whether the webserver has reloaded without the project's vhosts
     */
    public function deleteAccountRow(ModelsUser $user, ?KeptBackups $kept = null): bool
    {
        IpAssignLock::run(static function () use ($user, $kept): void {
            if ($kept === null) {
                $user->delete();
            } else {
                $kept->detachDeleting($user);
            }
        });
        $this->deleteLeftoverDomains();
        try {
            $reloaded = $this->system->rebuildAfterDomainsRemoved();
        } catch (\Throwable $e) {
            Log::warning("Webserver rebuild after deleting '{$user->username}' failed, queued again: ".$e->getMessage());
            $this->queueRebuildAfterDelete($user->username);

            return false;
        }
        $this->removeReleasedAddresses($user->releasedIpAddresses());

        return $reloaded;
    }

    /**
     * The project's addresses come off the host interface as an unassign takes them off, once the rebuilt config no
     * longer listens on them: a dedicated one left there answers for no project. Only an address the engine put on the
     * host comes off; one the host carried before is the host's own. Best-effort, as there.
     *
     * @param  Collection<int, IpAssigned>  $addresses
     */
    private function removeReleasedAddresses(Collection $addresses): void
    {
        $cleanup = new HostIpCleanup($this->system);
        foreach ($addresses as $address) {
            if ($address->ipSubnet !== null && $address->added_to_host) {
                $cleanup->removeUnusedAddress($address, $address->ipSubnet);
            }
        }
    }

    /** {@see Projects::removeHomeHoldingOnlyWebserverCache()}; a failure is only logged, the project is gone either way. */
    private function removeHomeLeftByWebserver(): void
    {
        if (! $this->homeDirectoryExists()) {
            return;
        }
        try {
            $this->system->projects()->removeHomeHoldingOnlyWebserverCache($this->homeDirPath());
        } catch (\Throwable $e) {
            Log::warning("Could not remove the webserver cache left in the home of deleted '{$this->username()}': ".$e->getMessage());
        }
    }

    /** A request under way when the delete began can add a domain once the project's are deleted; the rebuild drops its vhost. */
    private function deleteLeftoverDomains(): void
    {
        try {
            $names = DomainModel::deleteWithoutProject();
        } catch (\Throwable $e) {
            Log::warning('Could not delete the domains left without a project: '.$e->getMessage());

            return;
        }
        if ($names !== []) {
            Log::warning('Deleted the domains left without a project: '.implode(', ', $names));
        }
    }

    private function queueRebuildAfterDelete(string $username): void
    {
        try {
            RebuildDomainConfigs::dispatch()->delay(now()->addSeconds(self::REBUILD_AFTER_DELETE_DELAY_SECONDS));
        } catch (\Throwable $e) {
            Log::warning("Could not queue the webserver rebuild after deleting '{$username}': ".$e->getMessage());
        }
    }

    public function tearDownHosting(): void
    {
        try {
            if ($this->exists()) {
                $this->deprovision();
                $this->refreshMailSenders();

                return;
            }
        } catch (\Exception $e) {
            Log::warning(
                "Could not deprovision project for user '{$this->username()}': ".$e->getMessage(),
                ['exception' => $e],
            );
        }

        $this->removeDindRuntimeQuietly();
        $this->tearDownLinuxIsolation();
        $this->refreshMailSenders();
    }

    /**
     * The relay names a project's domains by the address its account container holds, and Docker gives that address
     * to the next container once this one stops or goes.
     */
    private function refreshMailSenders(): void
    {
        $this->system->exim()->refreshSenderMapAfterChangeOf($this->username());
    }

    private function removeDindRuntimeQuietly(): void
    {
        if (! $this->runtime instanceof Dind) {
            return;
        }

        try {
            $this->runtime->remove();
        } catch (\Exception $e) {
            Log::warning(
                "Could not remove DinD runtime for user '{$this->username()}': ".$e->getMessage(),
                ['exception' => $e],
            );
        }
    }

    /** The DinD deploy pipeline; null for a project on a plain template. */
    public function deployment(): ?DeploymentWorkflow
    {
        return $this->runtime instanceof Dind ? $this->runtime->deployment() : null;
    }

    /**
     * Run a project's first deploy. A template project goes through the same
     * workflow as DinD, with its own mechanics, and is rolled back on failure.
     */
    public function runDeployment(?DeployLogger $deployLogger = null, ?callable $beforeRollback = null): void
    {
        ($this->deployment() ?? $this->templateDeployment())->run($deployLogger, $beforeRollback);
    }

    private function templateDeployment(): DeploymentWorkflow
    {
        return $this->templateDeployment ??= DeploymentWorkflow::forMechanics(
            new TemplateDeployMechanics($this),
            new RollBackProject,
            explainNoiseOnlyOutput: false,
        );
    }

    /**
     * Rebuild the project from its source. Only a DinD project has a source to
     * re-ingest; a template project has its host side recreated instead.
     */
    public function rebuildFromSource(?DeployLogger $deployLogger = null, ?string $zipPath = null, ArchiveImportMode $mode = ArchiveImportMode::Replace): void
    {
        if ($this->runtime instanceof Dind) {
            $this->deployment()->rebuildFromSource($deployLogger, $zipPath, $mode);

            return;
        }

        $this->recreateHostSideUnderDeployLock();
    }

    /**
     * Holds the lock a DinD rebuild takes through its deploy log: a delete holds it
     * too, and this would otherwise recreate the account that delete is removing,
     * or, from a model read before it, the account it removed.
     *
     * Only a PHP hosting project reaches here. A running PHP container is refreshed
     * in place (see refreshRunningHostSide()); a stopped one is recreated.
     */
    private function recreateHostSideUnderDeployLock(): void
    {
        $lock = DeployLock::acquireFor($this->username());
        try {
            $this->model->assertNotDeletedElsewhere();
            $this->prepareLinuxIsolation();
            if ($this->isRunning()) {
                $this->refreshRunningHostSide();
            } else {
                $this->recreateOuterCompose();
            }
            $this->restoreMissingDomainRoots();
            $this->applyLimitsSavedDuringRebuild();
        } finally {
            $lock->release();
        }
    }

    /**
     * A first deploy cut before it published its domains (a host restart) leaves their rows without the folders, and the
     * account cannot make one itself in its root-owned home: the rebuild that retries it makes them.
     */
    private function restoreMissingDomainRoots(): void
    {
        foreach ($this->model->getDomains() as $domain) {
            $this->domain($domain)->createMissingDomainRootDir();
        }
    }

    /**
     * The rebuild set the quota and rendered the container from the limits it started with: a limit saved meanwhile
     * was put on the container the rebuild then replaced, or set before the rebuild's own quota.
     */
    private function applyLimitsSavedDuringRebuild(): void
    {
        $runtime = $this->runtime();
        if (! $runtime instanceof PhpHosting) {
            return;
        }
        try {
            StoredLimits::apply($this->model, function (array $changed) use ($runtime): void {
                if (array_intersect($changed, StoredLimits::QUOTA_KEYS) !== []) {
                    $this->configureQuota();
                }
                if (in_array('memory_limit', $changed, true)) {
                    $runtime->applyMemoryLimit();
                }
                if (in_array('cpu_limit', $changed, true)) {
                    $runtime->applyCpuLimit();
                }
            });
        } catch (\Throwable $e) {
            Log::warning("Limits saved while project {$this->username()} was rebuilt are not applied yet: {$e->getMessage()}");
        }
    }

    /**
     * Re-renders the running PHP container's compose files and runs `up` without a
     * `down`. Compose recreates the one container only when its config changed (for
     * example a new memory or CPU limit), so an unchanged project keeps running.
     * A running DinD account must never take this path: its outer container holds the
     * user's apps, which is why recreateOuterCompose() leaves a running account alone.
     */
    private function refreshRunningHostSide(): void
    {
        $fpm = $this->fpmRebuild();
        $this->createFromTemplate();
        $this->up();
        $fpm?->apply();
    }

    /** What the rebuild writes reaches the running php-fpm, which reads it only when it starts or reloads. */
    private function fpmRebuild(): ?FpmRebuild
    {
        return $this->runtime instanceof PhpHosting ? FpmRebuild::before($this->runtime) : null;
    }

    /**
     * A running account keeps its directories, but its quota is set again too: a rebuild is how an operator brings the
     * enforced disk and inode limits back to the stored ones, and setquota changes nothing for a running process.
     */
    public function prepareLinuxIsolation(): void
    {
        if ($this->isRunning()) {
            $this->syncLinuxUser();
            $this->configureQuota();

            return;
        }

        $this->createHomeDir();
        $this->createProjectDir();
        $this->syncLinuxUser();
        $this->configureQuota();
    }

    public function recreateOuterCompose(): void
    {
        if ($this->isRunning()) {
            return;
        }

        $fpm = $this->fpmRebuild();
        $this->createFromTemplate();
        $this->buildIfMissing();
        $this->down();
        $this->up();
        $fpm?->apply();
    }

    public function importProjectArchive(string $zipPath, ArchiveImportMode $mode = ArchiveImportMode::Replace): void
    {
        $this->requireDindRuntime()->importProjectArchive($zipPath, $mode);
    }

    public function preCheckUserApp(): void
    {
        $this->requireDindRuntime()->preCheckFromSources();
    }

    public function cloneUserApp(): void
    {
        (new Dind\Source\GitRepository($this->requireDindRuntime()))->cloneConfiguredRepository();
    }

    public function prepareUserAppFromSources(): void
    {
        if (! $this->runtime instanceof Dind) {
            return;
        }

        $this->runtime->prepareFromSources();
    }

    public function rebuildDomains(): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->rebuildDomains();
        }
    }

    public function deleteAllDomainsConfigs(): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->deleteAllDomainsConfigs();
        }
    }

    /**
     * @return list<string>
     */
    public function listDomains(): array
    {
        if ($this->runtime instanceof PhpHosting) {
            return $this->runtime->fpmApache()?->listDomains($this->runtime) ?? [];
        }

        return [];
    }

    /**
     * @param  list<string>  $domainNames
     */
    public function deleteDomainsConfigs(array $domainNames): void
    {
        if ($this->runtime instanceof PhpHosting) {
            $this->runtime->fpmApache()?->deleteDomainsConfigs($this->runtime, $domainNames);
        }
    }

    public function start(): void
    {
        $this->runtime->start();
        $this->runtime->awaitReady();
        $this->refreshMailSenders();
    }

    public function stop(): void
    {
        $this->runtime->stop();
        $this->refreshMailSenders();
    }

    public function up(): void
    {
        $this->start();
    }

    public function down(): void
    {
        $this->stop();
    }

    public function createFromTemplate(): void
    {
        $this->runtime->materialize();
    }

    public function isRunning(): bool
    {
        return $this->runtime->isRunning();
    }

    public function waitForAllRunning(int $tries = 12, int $intervalSeconds = 5): void
    {
        $this->runtime->awaitReady($tries, $intervalSeconds);
    }

    public function build(): void
    {
        $this->runtime->build();
    }

    public function buildIfMissing(): void
    {
        $this->runtime->buildIfMissing();
    }

    /**
     * Whether the account has an application to start. A DinD account made from
     * the template alone has none until a deploy sets its strategy.
     */
    public function hasUserApp(): bool
    {
        return $this->runtime instanceof Dind && $this->runtime->app() !== null;
    }

    /**
     * $forceRecreate recreates every container, so none keeps a mount of files or volumes put back under it.
     *
     * @return array{stdout: string, stderr: string, exit_code: ?int}
     */
    public function startUserApp(bool $forceRecreate = false): array
    {
        if (! $this->runtime instanceof Dind) {
            throw new \RuntimeException('startUserApp is not available for this project type.');
        }

        $app = $this->runtime->app();
        if ($app === null) {
            throw new \RuntimeException('Cannot start application before deploy strategy is set.');
        }

        return $app->start($forceRecreate);
    }

    /**
     * Why the user app just started is not running, read as a deploy reads it
     * ({@see Dind\AppHealth::startFailure()}); null when it runs or there is none.
     */
    public function startedAppFailure(): ?string
    {
        if (! $this->hasUserApp() || ! $this->runtime instanceof Dind) {
            return null;
        }

        return $this->runtime->appHealth()->startFailure();
    }

    public function syncGeneratedProxyRules(): void
    {
        if (! $this->runtime instanceof Dind) {
            return;
        }
        $this->runtime->networking()->detectAndCreateProxyRules($this->model);
    }

    public function abortRunningDeploy(bool $stopInnerDocker = true, bool $removeVolumes = false): void
    {
        if ($this->runtime instanceof Dind) {
            $this->runtime->abortRunningDeploy($stopInnerDocker, $removeVolumes);
        }
    }

    public function cancelRunningDeploy(): void
    {
        if ($this->runtime instanceof Dind) {
            $this->runtime->cancelRunningDeploy();
        }
    }

    public function copyVolumeDataFrom(self $source): int
    {
        $volumes = $this->copyVolumesForClone();
        $from = $source->copyVolumesForClone();
        if ($volumes === null || $from === null) {
            return 0;
        }

        return $volumes->copyVolumeDataFrom($from);
    }

    public function copyVolumeDataToIncoming(self $source): int
    {
        $volumes = $this->copyVolumesForClone();
        $from = $source->copyVolumesForClone();
        if ($volumes === null || $from === null) {
            return 0;
        }

        return $volumes->copyVolumeDataToIncoming($from);
    }

    /**
     * A warning for each anonymous volume with data this project's copy or
     * backup leaves out ({@see CopyVolumes::anonymousVolumeWarnings()}).
     *
     * @return list<string>
     */
    public function anonymousVolumeWarnings(string $missedBy = 'copied'): array
    {
        return $this->copyVolumesForClone()?->anonymousVolumeWarnings($missedBy) ?? [];
    }

    public function copyVolumesForClone(): ?CopyVolumes
    {
        if ($this->runtime()->kind() !== 'dind') {
            return null;
        }

        if (! $this->runtime instanceof Dind) {
            return null;
        }
        $app = $this->runtime->app();
        if ($app === null) {
            return null;
        }

        return $app->copyVolumes();
    }

    /**
     * Point a run file copied from $source at this project's own database and
     * address ({@see CopiedRunFile}): the one at $path, or the project's own.
     */
    public function repointCopiedRunFile(ModelsUser $source, ?string $path = null): void
    {
        $this->repointRunFileCopiedFrom(new CopiedFromProject($source), $path);
    }

    /** {@see repointCopiedRunFile()} for files copied from a project known by what they name of it. */
    public function repointRunFileCopiedFrom(CopiedFrom $source, ?string $path = null): void
    {
        if ($this->runtime instanceof Dind) {
            (new CopiedRunFile($this->runtime))->repoint($source, $path ?? $this->runtime->userAppComposeFilePath());
        }
    }

    /** Whether the first deploy's install commands have yet to finish ({@see InstallProgress}). */
    public function hasUnfinishedInstall(): bool
    {
        $runtime = $this->runtime();

        return $runtime instanceof Dind && (new InstallProgress($runtime))->finished() === false;
    }

    /** The copied data is installed already: the run file's first start must not install over it. */
    public function finishCopiedInstall(): void
    {
        if ($this->runtime instanceof Dind) {
            $this->runtime->composeWriter()->finishInstall();
        }
    }

    /** Files the copied application wrote with $source's database login get this project's ({@see CopiedAppFiles}). */
    public function repointCopiedAppFiles(ModelsUser $source): void
    {
        $this->repointAppFilesCopiedFrom(new CopiedFromProject($source));
    }

    public function repointAppFilesCopiedFrom(CopiedFrom $source): void
    {
        if ($this->runtime instanceof Dind) {
            (new CopiedAppFiles($this->runtime))->repointFrom($source);
        }
    }

    /**
     * A copy's databases beside the application's, and their users, renamed for this project with their passwords kept:
     * each name changes in the copied files ({@see CopiedAppFiles::renameDatabaseLogins()}) and in the stored env vars a
     * rebuild writes them from.
     *
     * @param  array<string, string>  $names  source database or user => this project's
     */
    public function renameCopiedDatabaseLogins(array $names): void
    {
        $this->renameDatabaseLoginsInFiles($names);
        $this->renameDatabaseLoginsInEnvVars($names);
    }

    /**
     * @param  array<string, string>  $names  source database or user => this project's
     *
     * @throws \Throwable when a file could not be rewritten: it still names the source's database
     */
    public function renameDatabaseLoginsInFiles(array $names): void
    {
        if ($names !== [] && $this->runtime instanceof Dind) {
            (new CopiedAppFiles($this->runtime))->renameDatabaseLogins($names);
        }
    }

    /** @param  array<string, string>  $names  source database or user => this project's */
    public function renameDatabaseLoginsInEnvVars(array $names): void
    {
        if ($names === [] || ! $this->runtime instanceof Dind) {
            return;
        }
        $vars = $this->model->getDetails()['env_vars'] ?? null;
        if (! is_array($vars)) {
            return;
        }
        $renamed = array_map(static fn (mixed $value): mixed => is_string($value) ? strtr($value, $names) : $value, $vars);
        if ($renamed !== $vars) {
            $this->model->setDetails(['env_vars' => $renamed]);
            $this->model->save();
        }
    }

    /** The login a recipe generated for $source, which the copied data was set up with, delivered to this account. */
    public function adoptCopiedAppCredentials(ModelsUser $source): void
    {
        $this->adoptAppCredentialsCopiedFrom(new CopiedFromProject($source));
    }

    public function adoptAppCredentialsCopiedFrom(CopiedFrom $source): void
    {
        $stored = $source->appCredentials();
        if ($this->runtime instanceof Dind && $stored !== null) {
            (new AppCredentialDelivery($this->runtime))->adoptCopied($stored);
        }
    }

    /** The login the project holds written into its account again ({@see AppCredentialDelivery::deliverStored()}). */
    public function deliverStoredAppCredentials(): void
    {
        if ($this->runtime instanceof Dind) {
            (new AppCredentialDelivery($this->runtime))->deliverStored();
        }
    }

    /**
     * Store the env vars the files copied from $source were written with, so
     * the next rebuild writes them again instead of dropping or reverting them.
     */
    public function adoptCopiedEnvVars(ModelsUser $source): void
    {
        $this->adoptEnvVarsCopiedFrom(new CopiedFromProject($source));
    }

    public function adoptEnvVarsCopiedFrom(CopiedFrom $source): void
    {
        if (! $this->runtime instanceof Dind) {
            return;
        }
        $details = ModelsUser::copiedEnvDetails($source->details());
        if (is_array($details['env_vars'])) {
            $details['env_vars'] = (new CopiedRunFile($this->runtime))
                ->repointedEnvVars($source, ApiAccess::withoutReservedKeys($details['env_vars']));
        }
        if ($this->holdsDetails($details)) {
            return;
        }
        $this->model->setDetails($details);
        $this->model->save();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function holdsDetails(array $details): bool
    {
        $current = $this->model->getDetails();
        foreach ($details as $key => $value) {
            if (($current[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the images a run file copied into this project names into its account
     * ({@see CopiedImages}): the one at $path, or the project's own.
     */
    public function provideCopiedImages(?string $path = null): void
    {
        if ($this->runtime instanceof Dind && $this->hasUserApp()) {
            (new CopiedImages($this->runtime))->provide($path ?? $this->runtime->userAppComposeFilePath());
        }
    }

    /** The `build:` images of this project's run file, built in its account ({@see CopiedImages::build()}). */
    public function buildCopiedImages(): void
    {
        if ($this->runtime instanceof Dind && $this->hasUserApp()) {
            (new CopiedImages($this->runtime))->build($this->runtime->userAppComposeFilePath());
        }
    }

    /**
     * The image this project's account has under the tag a copied Railpack run file at $path names, held aside before
     * {@see provideCopiedImages()} builds it again; null when there is none.
     */
    public function holdCopiedImage(string $path): ?HeldImage
    {
        if ($this->runtime instanceof Dind && $this->hasUserApp()) {
            return (new CopiedImages($this->runtime))->holdRailpackImage($path);
        }

        return null;
    }

    /**
     * $sourceRunning for a first copy taken while the source app still runs, so the one taken once
     * it is stopped moves only what changed: a file the app removes meanwhile is not an error.
     */
    public function copyHomeDirFrom(self $source, bool $sourceRunning = false): void
    {
        $src = rtrim($source->homeDirPath(), '/').'/';
        $dest = rtrim($this->homeDirPath(), '/').'/';

        $this->runCopyProcess(
            $this->isDindTemplate()
                ? Privileged::files()->mirrorExcluding($src, $dest, ['docker/'])
                : Privileged::files()->mirror($src, $dest),
            'Failed to rsync home directory from source',
            $sourceRunning ? [self::RSYNC_VANISHED_FILES] : [],
        );

        $this->fixPermissions();
    }

    public function copyProjectConfigFrom(self $source): void
    {
        $srcProject = rtrim($source->projectDirPath(), '/');
        $destProject = rtrim($this->projectDirPath(), '/');

        $subdirs = ['redis/conf.d', 'php-fpm/pool.d'];
        foreach ($subdirs as $subdir) {
            $srcDir = "{$srcProject}/{$subdir}";
            $destDir = "{$destProject}/{$subdir}";
            if (! is_dir($srcDir)) {
                continue;
            }
            $this->runCopyProcess(
                Privileged::files()->mirror($srcDir, $destDir),
                "Failed to rsync project config '{$subdir}' from source"
            );
        }

        $this->system->runProcess(Privileged::files()->changeOwnerRecursively('www-data:www-data', $destProject));
        $this->cron()->ensureCrontabFile($this->model()->getChownString());
    }

    /** Each PHP version's custom php.ini of the source, which lives beside the home; an empty one is left to the template. */
    public function copyCustomIniFrom(self $source): void
    {
        $files = $this->system->filesystem();
        $sourceDir = rtrim($source->projectDirPath(), '/');
        foreach (glob($sourceDir.'/php/*/custom.ini') ?: [] as $ini) {
            $contents = is_file($ini) ? $files->fileGetContents($ini) : '';
            if (trim($contents) !== '') {
                $files->writeFileReplacingPath(rtrim($this->projectDirPath(), '/').substr($ini, strlen($sourceDir)), $contents);
            }
        }
    }

    /**
     * The source's crontab with every job behind `# `, so the copy does not run them beside its source; an empty one is
     * left to the template.
     *
     * @return list<string> the source's cron jobs, which the copy has disabled
     */
    public function copyCronDisabledFrom(self $source): array
    {
        $crontab = Cron::disabled($source->cron()->contents());
        if (trim($crontab['crontab']) !== '') {
            $this->system->filesystem()->writeFileReplacingPath($this->cron()->crontabPath(), $crontab['crontab']);
            $this->cron()->ensureCrontabFile($this->model()->getChownString());
        }

        return $crontab['jobs'];
    }

    public function createDirectories(): void
    {
        $this->createHomeDirectory();
        $this->createEngineDirectory();
    }

    public function createHomeDir(): void
    {
        $this->createHomeDirectory();
    }

    public function createProjectDir(): void
    {
        $this->createEngineDirectory();
    }

    public function hostingExists(): bool
    {
        return $this->linuxUserExists()
            || $this->homeDirectoryExists()
            || $this->engineDirectoryExists();
    }

    /**
     * @return array{UID: int, GID: int}
     */
    public function syncLinuxUser(): array
    {
        $identity = $this->linuxUserExists()
            ? $this->readLinuxIdentity()
            : $this->createLinuxUser();

        $this->model->setDetails([
            'UID' => $identity['UID'],
            'GID' => $identity['GID'],
        ]);

        return $identity;
    }

    /**
     * @return array{UID: int, GID: int}
     */
    public function createLinuxUser(): array
    {
        $this->system->execOnHost(Privileged::users()->create($this->username(), $this->homeDirPath()));

        return $this->readLinuxIdentity();
    }

    /**
     * @return array{UID: int, GID: int}
     */
    public function readLinuxIdentity(): array
    {
        return [
            'UID' => (int) $this->system->execOnHost(Privileged::users()->uid($this->username())),
            'GID' => (int) $this->system->execOnHost(Privileged::users()->gid($this->username())),
        ];
    }

    /**
     * False when a limit was asked for and setquota refused it -- typically
     * because quota is off on the host filesystem, so it is not enforced.
     */
    public function configureQuota(): bool
    {
        $this->quotaRefusal = null;
        $limitBlocks = self::quotaValue($this->model->getDiskSpaceLimit(), 1024);
        $limitInodes = self::quotaValue($this->model->getInodesLimit(), 1);

        $mountPoint = $this->system->filesystem()->getHomeFilesystemMountPoint();
        $process = $this->system->runProcessOnHost(Privileged::users()->setQuota($this->username(), $limitBlocks, $limitInodes, $mountPoint));

        $unlimitedNeedsNoQuota = $limitBlocks === 0 && $limitInodes === 0;
        if ($process->getExitCode() === 0 || $unlimitedNeedsNoQuota) {
            return true;
        }

        $this->warnQuotaNotEnforced($limitBlocks, $limitInodes, $mountPoint, $process);
        if (preg_match(self::LIMIT_REFUSED, $process->getErrorOutput(), $refusal) === 1) {
            $this->quotaRefusal = trim($refusal[0]);
        }

        return false;
    }

    /**
     * setquota's message when the last configureQuota() failed on the limits themselves, null otherwise. Such a
     * failure changes nothing, so the account kept the quota it had before, possibly a previous holder of its uid's.
     */
    public function quotaRefusal(): ?string
    {
        return $this->quotaRefusal;
    }

    /**
     * setquota's refusal of a number it cannot parse, or the kernel's of one it cannot hold. A filesystem without
     * quota fails with other words and stays a warning: every limit fails there alike.
     */
    private const LIMIT_REFUSED = '/[^\n]*(?:Bad (?:block|inode) (?:soft|hard)limit|Numerical result out of range)[^\n]*/';

    /**
     * The setquota value for a limit, where 0 means no limit: unset and UNLIMITED. A limit of 0 is a real zero
     * ({@see ResourceLimit}) and was stored and reported as a 0 MB cap while it switched the quota off, so it gets
     * the smallest limit setquota can carry: one block, or one inode.
     */
    private static function quotaValue(?int $limit, int $unit): int
    {
        if ($limit === null || ResourceLimit::isUnlimited($limit)) {
            return 0;
        }

        return max(1, $limit * $unit);
    }

    private function warnQuotaNotEnforced(int $limitBlocks, int $limitInodes, string $mountPoint, Process $process): void
    {
        Log::warning(sprintf(
            'Disk limit for project %s (%d MB, %d inodes) is NOT enforced: setquota on %s failed: %s. '
            .'Turn quota on with scripts/configure-quota.sh.',
            $this->username(),
            intdiv($limitBlocks, 1024),
            $limitInodes,
            $mountPoint,
            trim($process->getErrorOutput()) ?: 'exit '.(string) $process->getExitCode(),
        ));
    }

    /**
     * Hands the home to the account: its ancestors stay root-owned and not group/world
     * writable, the contents go to the account, and the protected dirs are restored.
     */
    public function fixPermissions(): void
    {
        $ids = $this->accountIds();
        if ($ids === null) {
            return;
        }
        [$uid, $gid] = $ids;
        $home = rtrim($this->homeDirPath(), '/');

        foreach (self::pathAndAncestorsTopDown($home) as $dir) {
            $this->secureRootOwnedDirectory($dir);
        }
        $this->chownTree($home, $uid, $gid);
        $this->restoreProtectedDirectories($home);
        $this->restoreCookieIsolationPrepend();
        $this->chownLscacheDirectories($home, $uid);
    }

    /**
     * Hands a staged home copy to the account under the home's own rules: its contents go to the account, the directory
     * stays root-owned like the home root, so the account uses the copy but cannot add or swap its top-level entries.
     */
    public function handStagedHomeToAccount(string $stagedHome): void
    {
        $ids = $this->accountIds();
        if ($ids === null) {
            return;
        }
        $stagedHome = rtrim($stagedHome, '/');

        $this->secureRootOwnedDirectory($stagedHome);
        $this->chownTree($stagedHome, $ids[0], $ids[1]);
        $this->restoreProtectedDirectories($stagedHome);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function accountIds(): ?array
    {
        $uid = $this->model->getUid();
        $gid = $this->model->getGid();
        if (! $uid || ! $gid) {
            Log::warning("Cannot fix file permissions for user {$this->username()}, UID/GID is missing");

            return null;
        }

        return [$uid, $gid];
    }

    /**
     * @return list<string>
     */
    private static function pathAndAncestorsTopDown(string $path): array
    {
        $dir = $path;
        $dirs = [];
        while ($dir !== '/' && $dir !== '' && ! in_array($dir, $dirs, true)) {
            $dirs[] = $dir;
            $dir = dirname($dir);
        }

        return array_reverse($dirs);
    }

    private function secureRootOwnedDirectory(string $dir): void
    {
        $info = @stat($dir);
        if ($info === false) {
            throw new \RuntimeException("Directory does not exist: $dir");
        }
        if ($info['uid'] !== 0 || $info['gid'] !== 0) {
            $this->system->runProcess(Privileged::files()->changeOwner('root:root', $dir));
        }
        if (($info['mode'] & 022) !== 0) {
            $this->system->runProcess(Privileged::files()->changeMode('755', $dir));
        }
    }

    /**
     * Leaves a dind account's `docker/` to the inner daemon.
     */
    private function chownTree(string $root, int $uid, int $gid): void
    {
        $this->system->runProcess(Privileged::files()->handTreeToAccount($root, $uid, $gid, $this->isDindTemplate()));
    }

    private function restoreProtectedDirectories(string $home): void
    {
        $dockerDir = "{$home}/docker";
        if ($this->isDindTemplate() && $this->isRealDirectory($dockerDir)) {
            $this->system->runProcess(Privileged::files()->changeOwner('root:root', $dockerDir));
        }
        $trace = $home.'/'.self::ENGINE_TRACE;
        if ($this->isRealDirectory($trace)) {
            $this->system->runProcess(Privileged::files()->changeMode('700', $trace));
        }
    }

    private function restoreCookieIsolationPrepend(): void
    {
        try {
            $this->system->webserver()->keepCookieIsolationPrepend($this->model);
        } catch (\Throwable $e) {
            Log::warning("The PHP prepend of {$this->username()} was not written again: {$e->getMessage()}");
        }
    }

    private function chownLscacheDirectories(string $home, int $uid): void
    {
        foreach ($this->model->getDomains() as $domain) {
            $lscacheDir = $home.'/'.$domain->domain.'/.lscache';
            if ($this->isRealDirectory($lscacheDir)) {
                $this->system->runProcess(Privileged::files()->changeOwnerRecursively('nobody:'.$uid, $lscacheDir));
            }
        }
    }

    /** chown and chmod follow a link named on their command line, so a link is never one of these directories. */
    private function isRealDirectory(string $path): bool
    {
        $filesystem = $this->system->filesystem();
        if (! $filesystem->isSymlink($path)) {
            return $filesystem->directoryExists($path);
        }
        Log::warning("Leaving '{$path}' alone while fixing permissions: it is a symbolic link.");

        return false;
    }

    private function isDindTemplate(): bool
    {
        return $this->model->getTemplate() === 'dind';
    }

    public function tearDownLinuxIsolation(): void
    {
        $this->removeLinuxUser();
        if ($this->homeDirectoryExists()) {
            $this->deleteHomeDirectory();
        }
        if ($this->engineDirectoryExists()) {
            $this->deleteEngineDirectory();
        }
    }

    /**
     * The account goes first, and the home only once the host says the account is gone: a home removed for an account
     * that is still there leaves the name refused and the files lost.
     */
    private function removeLinuxUser(): void
    {
        if (! $this->linuxUserExists()) {
            return;
        }

        $this->releaseQuota();
        $this->deleteLinuxUser();

        if ($this->linuxUserExists()) {
            throw new \RuntimeException(
                "The account '{$this->username()}' is still on this server after its removal was asked for, so nothing "
                .'else was removed.'
            );
        }
    }

    public function linuxUserExists(): bool
    {
        return $this->system->isUidExists($this->username());
    }

    public function homeDirectoryExists(): bool
    {
        return is_dir($this->homeDirPath());
    }

    public function engineDirectoryExists(): bool
    {
        return is_dir($this->projectDirPath());
    }

    /**
     * `.panelalpha` holds generated secrets and tunnel tokens, so it is closed to all but its owner. It is made in the
     * same step as the home: a create stopped between the two left a home without it, which the orphan tools leave to
     * the operator as one the engine did not make.
     */
    private function createHomeDirectory(): void
    {
        $home = $this->homeDirPath();
        $files = Privileged::files();
        $this->system->exec($files->makeDirectories($home.'/'.self::ENGINE_TRACE));
        $this->system->exec($files->changeOwner('root:root', $home));
        $this->system->exec($files->changeMode('700', $home.'/'.self::ENGINE_TRACE));
    }

    /**
     * WP-CLI on classic hosting runs as the tenant, who cannot create it in a root-owned home; made on first use, so a
     * project that never runs WP-CLI has none. Containers run it with HOME=/tmp.
     */
    private function ensureWpCliHome(): void
    {
        $dir = $this->homeDirPath().'/.wp-cli';
        if (! is_dir($dir)) {
            $this->system->exec(Privileged::files()->makeDirectories($dir));
        }
        $this->handWpCliHomeToAccount($dir);
    }

    /**
     * Root makes it after the home was handed to the account, so it is handed over here, and one an earlier run left
     * root's too: WP-CLI caches in it as the account, and a restore that keeps existing files merges into it as the
     * account, which tar cannot do in a directory the account does not own.
     */
    private function handWpCliHomeToAccount(string $dir): void
    {
        $uid = $this->model->getUid();
        $gid = $this->model->getGid();
        if ($uid === null || $gid === null) {
            return;
        }
        $info = @lstat($dir);
        if ($info !== false && ($info['mode'] & 0170000) !== 0040000) {
            return;
        }
        if ($info !== false && $info['uid'] === $uid && $info['gid'] === $gid) {
            return;
        }
        // Best effort: WP-CLI still runs with a directory it cannot write, only without its cache.
        // Recursive, so a cache root wrote in it follows; the broker takes a link it meets, never what it points at.
        $process = $this->system->runProcess(Privileged::files()->changeOwnerRecursively("{$uid}:{$gid}", $dir));
        if (! $process->isSuccessful()) {
            Log::warning("Could not hand {$dir} to the account: ".trim($process->getErrorOutput()));
        }
    }

    private function createEngineDirectory(): void
    {
        $dir = $this->projectDirPath();
        $this->system->exec(Privileged::files()->makeDirectories($dir));
        $this->system->exec(Privileged::files()->changeOwnerRecursively('www-data:www-data', $dir));
    }

    /**
     * userdel leaves the quota on the uid, and the next account handed that uid would start under it. Best effort: a
     * host without quota refuses this alike, and the account must still go.
     */
    private function releaseQuota(): void
    {
        try {
            $mountPoint = $this->system->filesystem()->getHomeFilesystemMountPoint();
            $this->system->runProcessOnHost(Privileged::users()->setQuota($this->username(), 0, 0, $mountPoint));
        } catch (\Throwable $e) {
            Log::warning("Could not clear the quota of '{$this->username()}' before its removal: ".$e->getMessage());
        }
    }

    private function deleteLinuxUser(): void
    {
        $this->system->execOnHost(Privileged::users()->delete($this->username()));
    }

    private function deleteHomeDirectory(): void
    {
        $this->system->exec(Privileged::files()->removeTree($this->homeDirPath()));
    }

    private function deleteEngineDirectory(): void
    {
        $this->system->exec(Privileged::files()->removeTree($this->projectDirPath()));
    }

    private function requireDindRuntime(): Dind
    {
        if (! $this->runtime instanceof Dind) {
            throw new \RuntimeException('This operation requires a DinD project.');
        }

        return $this->runtime;
    }

    private function rollbackProvision(\Throwable $failure): never
    {
        try {
            $this->runtime->remove();
            $this->refreshMailSenders();
            $this->tearDownLinuxIsolation();
        } catch (\Throwable $cleanupFailure) {
            Log::warning(
                "Cleanup after failed provision for '{$this->username()}' also failed: "
                .$cleanupFailure->getMessage(),
                ['exception' => $cleanupFailure],
            );
            throw $failure;
        }

        throw $failure;
    }

    /**
     * @param  list<string>  $cmd
     * @param  list<int>  $alsoAccepted  exit statuses that are not a failure here
     */
    private function runCopyProcess(array $cmd, string $context, array $alsoAccepted = []): void
    {
        $process = $this->system->runProcess($cmd);
        if ($process->isSuccessful() || in_array($process->getExitCode(), $alsoAccepted, true)) {
            return;
        }
        $output = trim($process->getErrorOutput().' '.$process->getOutput());
        throw new \RuntimeException($output !== '' ? "{$context}: {$output}" : $context);
    }
}
