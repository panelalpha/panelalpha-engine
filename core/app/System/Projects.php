<?php

namespace App\System;

use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Exceptions\RollbackIncompleteException;
use App\Http\Middleware\EnsureProjectNotSuspended;
use App\Jobs\CopyProject;
use App\Jobs\CreateStaging;
use App\Jobs\FillProject;
use App\Jobs\PushState;
use App\Jobs\RenameMysqlDatabase;
use App\Jobs\RenamePgsqlDatabase;
use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\DetectAppPort;
use App\Lib\Project\ClassicAppType;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\Restore\RestoredContainerSite;
use App\Models\Domain as DomainModel;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Project\CopyAttempt;
use App\System\Project\Dind;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\AppDatabaseCopy;
use App\System\Project\Dind\CopiedDatabaseLogins;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\HeldImage;
use App\System\Project\Dind\Paths;
use App\System\Project\Dind\ProvisionedAppDatabase;
use App\System\Project\EmptyTarget;
use App\System\Project\HomeSwap;
use App\System\Project\MaintenanceMode;
use App\System\Project\OtherDomainRoots;
use App\System\Project\PhpHosting\CopiedSite;
use App\System\Project\PhpHosting\WordPress\ContainerSiteCopy;
use App\System\Project\PhpHosting\WordPress\Install;
use App\System\Project\PhpHosting\WordPress\InstallLocator;
use App\System\Project\PhpHosting\WordPress\KeptSite;
use App\System\Project\PhpHosting\WordPress\SiteCopy;
use App\System\Project\PhpHosting\WordPress\UnclearInstall;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PushAttempt;
use App\System\Project\PushJournal;
use App\System\Project\RoutingBefore;
use App\System\Services\Mysql;
use App\System\Services\Mysql\AccountMap;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Mysql\DatabaseCopyResult;
use App\System\Services\Mysql\ImportAccount;
use App\System\Services\Mysql\RenamedNames;
use App\System\Services\Mysql\TableBaseline;
use App\System\Services\Mysql\TableReplacement;
use App\System\Services\Mysql\Tables;
use App\System\Services\Pgsql\ProjectDatabaseCopier;
use App\System\Services\Webserver\LiteSpeedPhpCookieIsolation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class Projects
{
    private const int PROCESS_TIMEOUT_SECONDS = 86400;

    private const array PUSH_SWAP_SKIP_ENTRIES = ['docker', '.incoming', '.pre-push', CopyVolumes::STAGING];

    /** The WordPress drop-ins a cache plugin writes into wp-content, which can name the paths of the site it was set up on. */
    private const array CACHE_DROP_INS = ['object-cache.php', 'advanced-cache.php'];

    /** What the webserver writes into a domain's directory by itself once the domain's vhost is live. */
    private const array WEBSERVER_CACHE_ENTRIES = ['.lscache'];

    /** What a domain's directory is filled with from the templates while nothing is deployed or restored into it yet. */
    private const array PLACEHOLDER_PAGES = ['public_html/index.html', 'public_html/.gitkeep'];

    /** A cache the webserver writes again right after it was removed is unlikely twice, let alone five times. */
    private const int CACHE_MOVE_ATTEMPTS = 5;

    /** WordPress answers its own 503 while this file is in its directory. */
    private const string WORDPRESS_MAINTENANCE_FILE = '.maintenance';

    /** WordPress ends maintenance 10 minutes after the file's time; dated ahead, a long copy stays covered. */
    private const int WORDPRESS_HOLD_SECONDS = 3000;

    public function __construct(
        protected EngineSystem $system,
    ) {}

    /** The rows given, never looked up again by name: a project that took a deleted one's name is not this copy's. */
    public function clone(ModelsUser $source, ModelsUser $target, bool $copyDatabases = true): ?DatabaseCopyResult
    {
        return $this->cloneOrCopy($source, $target, asStaging: false, copyDatabases: $copyDatabases);
    }

    public function copy(
        string $sourceUsername,
        string $targetUsername,
        bool $copyDatabases = true,
        ?callable $log = null,
    ): ?DatabaseCopyResult {
        $source = ModelsUser::findByUsernameOrFail($sourceUsername);
        $target = ModelsUser::findByUsernameOrFail($targetUsername);

        return $this->cloneOrCopy($source, $target, asStaging: true, copyDatabases: $copyDatabases, log: $log);
    }

    /**
     * A failure before the target runs the pushed app rolls the push back; once
     * it does, the push has committed and a failed cleanup only warns.
     *
     * @param  list<array{database: string, name: string}>|null  $tables
     * @param  (callable(string): void)|null  $log  told each step, for the task's log
     */
    public function pushToApp(
        string $sourceUsername,
        string $targetUsername,
        bool $files = true,
        bool $databases = true,
        ?array $tables = null,
        ?callable $log = null,
    ): DatabaseCopyResult {
        $log ??= static function (string $line): void {};
        $what = array_keys(array_filter(['the files' => $files, $tables !== null ? count($tables).' table(s)' : 'the databases' => $databases]));
        $log("Pushing {$sourceUsername} to {$targetUsername}: ".($what === [] ? 'nothing' : implode(' and ', $what)));
        $push = $this->preparePush($sourceUsername, $targetUsername, $files, $databases, $tables);

        try {
            $this->refuseUnfinishedPush($push);
            $this->prepareWhileRunning($push);
            $this->openPushJournal($push);
            $log('Pausing both apps for the copy');
            $this->pauseAppForCopy($push->fromProject);
            $this->pauseAppForCopy($push->toProject);
            $push->heldLive = $this->holdWordPressForPush($push, $push->keptSite?->install->dir);
            if ($databases) {
                $log('Copying the databases');
            }
            $this->copyPushDatabases($push);
            if ($files) {
                $log('Copying the files');
                $this->stagePushedFiles($push, intoTargetSite: true);
                $log('Swapping the pushed files in');
                $this->swapInPushedFiles($push);
            }
            $log("Starting {$targetUsername} with what was pushed");
            $this->startPushedTarget($push);
        } catch (\Throwable $e) {
            $log('Rolling the push back');
            $failure = $this->rollBackPush($push, $e);
            if ($push->heldLive) {
                $this->releaseWordPressAfterPush($push, bestEffort: true);
            }
            throw $failure;
        }

        $result = $this->commitPush($push);
        $copied = count($result->databasePairs());
        $log('Push finished'.($databases ? ": {$copied} database(s) copied" : ''));
        foreach ($result->warnings as $warning) {
            $log('Warning: '.$warning);
        }

        return $result;
    }

    /**
     * An empty project filled with a copy of another, staged and swapped in as a push is. A failure puts the target back
     * to empty: its own home, document root, routing and deploy fields, and none of the databases, users, routes or
     * application made for it.
     *
     * @param  callable(string): void  $log
     * @param  ?int  $sourceId  the source's row when queued, which the name must still name
     */
    public function fillFromProject(string $sourceUsername, string $targetUsername, bool $copyDatabases, callable $log, ?int $sourceId = null): DatabaseCopyResult
    {
        $fill = $this->prepareFill($sourceUsername, $targetUsername, $copyDatabases, $sourceId);
        $log("Copying project {$sourceUsername} into {$targetUsername}");

        try {
            $this->refuseUnfinishedPush($fill);
            $this->prepareWhileRunning($fill);
            $this->pauseAppForCopy($fill->fromProject);
            $this->pauseAppForCopy($fill->toProject);
            $this->copyFillDatabases($fill, $log);
            $this->stagePushedFiles($fill);
            $this->swapInPushedFiles($fill);
            $this->serveFilledSite($fill);
            $this->startPushedTarget($fill);
        } catch (\Throwable $e) {
            throw $this->rollBackFill($fill, $e);
        }

        $result = $this->commitFill($fill);
        $log('Copy finished');

        return $result;
    }

    private function prepareFill(string $sourceUsername, string $targetUsername, bool $copyDatabases, ?int $sourceId): PushAttempt
    {
        $from = ModelsUser::findByUsernameOrFail($sourceUsername);
        if ($sourceId !== null && (int) $from->getKey() !== $sourceId) {
            throw new \RuntimeException("Project '{$sourceUsername}' was deleted after this fill was queued, so nothing was copied.");
        }
        $to = ModelsUser::findByUsernameOrFail($targetUsername);
        app(EmptyTarget::class)->assert($to, ['type' => CreateShape::SOURCE_PROJECT, 'from' => $from->username]);
        $this->assertWordPressCanBeCopied($from, $copyDatabases);

        $targetSnapshot = ModelsUser::copiedDeploySnapshot($to->getDetails());
        if (self::isDind($to)) {
            $to->applyDeploySnapshotFrom($from);
            $to->save();
        }

        $fill = $this->newPushAttempt($from, $to, true, $copyDatabases, null, $targetSnapshot);
        $fill->keptRollbacks = file_exists($fill->rollbackDir) || is_link($fill->rollbackDir);

        return $fill;
    }

    /**
     * A container target gets an application database of its own, as a push gives one; a PHP hosting target gets new
     * databases and users under its prefix, as a copy does, and what was created is recorded for a rollback.
     *
     * @param  callable(string): void  $log
     */
    private function copyFillDatabases(PushAttempt $fill, callable $log): void
    {
        if (! $fill->databases) {
            return;
        }
        if ($fill->isDindDest) {
            $fill->result = $this->pushAppDatabase($fill->from, $fill->to, $fill->rollbackDir, $fill->rollbacks, $fill->provisioned);

            return;
        }

        $this->refuseTakenCopyNames($fill->from, $fill->to);
        $databases = $fill->to->mysqlDatabases()->pluck('database')->all();
        $users = $fill->to->mysqlUsers()->pluck('user')->all();
        try {
            $fill->result = $this->databaseCopier()->copyProjectDatabases($fill->from, $fill->to, $log);
        } finally {
            $fill->createdDatabases = array_values(array_diff($fill->to->mysqlDatabases()->pluck('database')->all(), $databases));
            $fill->createdUsers = array_values(array_diff($fill->to->mysqlUsers()->pluck('user')->all(), $users));
        }
    }

    /**
     * Checked again when the copy runs, before anything is created: the rollback drops every name the copy recorded,
     * and one that was already there is not the copy's to drop.
     */
    private function refuseTakenCopyNames(ModelsUser $source, ModelsUser $target): void
    {
        $taken = $this->copiedDatabaseNamesTaken($source, $target);
        if ($taken !== []) {
            throw new \RuntimeException("The copy's {$taken[0]['kind']} would be named '{$taken[0]['name']}', which already exists.");
        }
    }

    /**
     * The names a copy of $source's MySQL databases and users would take under $target's prefix that are already
     * taken, by any project or on the database server itself.
     *
     * @return list<array{kind: string, name: string}>
     */
    public function copiedDatabaseNamesTaken(ModelsUser $source, ModelsUser $target): array
    {
        return $this->copiedDatabaseNamesTakenUnder($source, $target->getMysqlPrefix());
    }

    /**
     * A clone or staging copy whose MySQL database or user would take a name that already exists is refused before
     * its account is made: it failed later on the SQL server with the server's raw error. A container copy makes its
     * application database under its own name, so only PHP hosting can collide.
     *
     * @throws ProblemException
     */
    public function assertCopiedDatabaseNamesFree(ModelsUser $source, string $destPrefix, bool $copyDatabases, string $field = 'new_username'): void
    {
        if (! $copyDatabases || self::isDind($source)) {
            return;
        }
        $taken = $this->copiedDatabaseNamesTakenUnder($source, $destPrefix);
        if ($taken !== []) {
            throw ProblemException::one($field, 'database_exists', "The copy's {$taken[0]['kind']} would be named "
                ."'{$taken[0]['name']}', which already exists. Choose another name for the copy.");
        }
    }

    /** @return list<array{kind: string, name: string}> */
    private function copiedDatabaseNamesTakenUnder(ModelsUser $source, string $destPrefix): array
    {
        $copied = static fn (string $name): string => DatabaseCopier::mapName($name, $source->getMysqlPrefix(), $destPrefix);

        return $this->databaseCopier()->namesTaken(
            array_map($copied, $source->mysqlDatabases->pluck('database')->all()),
            array_map($copied, $source->mysqlUsers->pluck('user')->all()),
        );
    }

    /** The target's domain serves what was copied: the copied app, or the source's document root under its own domain. */
    private function serveFilledSite(PushAttempt $fill): void
    {
        $domain = $fill->to->getMainDomain() ?? throw new \RuntimeException("Project '{$fill->to->username}' has no main domain.");
        if ($fill->isDindDest && $fill->toProject->hasUserApp()) {
            $this->routeToCopiedApp($fill, $domain);

            return;
        }

        $this->takeSourceDocumentRoot($fill, $domain);
        if (! $fill->isDindDest) {
            $this->pointCopiedWordPressAtItself($fill->from, $fill->to, $fill->result);
        }
    }

    private function routeToCopiedApp(PushAttempt $fill, DomainModel $domain): void
    {
        $fill->routingBefore = RoutingBefore::of($fill->to);
        $this->adoptAppPortFrom($fill->from, $fill->to, $fill->toProject);
        $fill->toProject->syncGeneratedProxyRules();
        $this->serveDomain($domain);
    }

    private function takeSourceDocumentRoot(PushAttempt $fill, DomainModel $domain): void
    {
        $documentRoot = self::rebasedDocumentRoot(self::sourceDocumentRoot($fill->from), $fill->from->domain, $fill->to->domain);
        if ($documentRoot === $domain->getDocumentRoot()) {
            return;
        }

        $fill->documentRootBefore = $domain->getDocumentRoot();
        $domain->setDocumentRoot($documentRoot);
        $domain->save();
        $this->serveDomain($domain);
    }

    private function serveDomain(DomainModel $domain): void
    {
        $domain->projectDomain()->rebuild();
        $this->system->reloadWebserver();
    }

    private function commitFill(PushAttempt $fill): DatabaseCopyResult
    {
        $this->releaseHeldImage($fill->heldImage);
        $result = $fill->result->withWarnings(
            $this->cleanupPushSuccess($fill->toProject, $fill->prePushDir, $fill->incomingDir, $fill->rollbackDir)
        );
        if ($fill->isDindDest) {
            $fill->toProject->adoptCopiedEnvVars($fill->from);
            $fill->toProject->renameDatabaseLoginsInEnvVars($fill->loginRenames);
        }
        $fill->to->markDeploySucceeded();
        $fill->to->setDetails(['error' => null]);
        $fill->to->save();

        return $result;
    }

    /** Undone as a push is, then what only a fill changes; the target is left empty, never discarded. */
    private function rollBackFill(PushAttempt $fill, \Throwable $e): \RuntimeException
    {
        $unrestored = [
            ...$this->removeCopiedApp($fill),
            ...$this->undoPush($fill, $e),
            ...$this->dropCreatedUsers($fill),
            ...$this->restoreFilledServing($fill),
        ];
        $this->cleanupIncomingDir($fill->incomingDir);
        $this->resumeBoth($fill->fromProject, $fill->toProject);
        if ($fill->unrestoredData === [] && ! $fill->keptRollbacks) {
            $this->removeRollbackDir($fill->rollbackDir);
        }

        return $this->failFill($fill->to, $e, $unrestored);
    }

    /** @return list<string> every step that could not be undone; the copy's run file must still be in place */
    private function removeCopiedApp(PushAttempt $fill): array
    {
        if (! $fill->isDindDest || ! $fill->homeSwap->hasStarted() || ! $fill->toProject->hasUserApp()) {
            return [];
        }
        try {
            $fill->toProject->abortRunningDeploy(stopInnerDocker: false, removeVolumes: true);
        } catch (\Throwable $e) {
            Log::error('Removing the copied application after a failed fill failed', [
                'username' => $fill->to->username,
                'exception' => $e->getMessage(),
            ]);

            return ['removing the copied application'];
        }

        return [];
    }

    /** @return list<string> every step that could not be undone */
    private function dropCreatedUsers(PushAttempt $fill): array
    {
        $failures = [];
        foreach ($fill->createdUsers as $user) {
            try {
                $this->system->mysql()->users()->deleteUser($user);
                $fill->to->mysqlUsers()->where('user', $user)->delete();
            } catch (\Throwable $e) {
                $failures[] = "dropping created database user '{$user}'";
                Log::warning("Fill cleanup failed for database user '{$user}': ".$e->getMessage());
            }
        }

        return $failures;
    }

    /** @return list<string> every step that could not be undone */
    private function restoreFilledServing(PushAttempt $fill): array
    {
        try {
            $this->restoreFilledDomain($fill);
            if (! $fill->isDindDest && ClassicAppType::of($fill->to) === ClassicAppType::WORDPRESS) {
                $this->classicAppType()->forgetInstall($fill->to);
            }
        } catch (\Throwable $e) {
            Log::error('Restoring the target\'s domain after a failed fill failed', [
                'username' => $fill->to->username,
                'exception' => $e->getMessage(),
            ]);

            return ["restoring the domain's document root and routing"];
        }

        return [];
    }

    private function restoreFilledDomain(PushAttempt $fill): void
    {
        if ($fill->routingBefore !== null) {
            $this->serveWithoutCopiedApp($fill->to, $fill->routingBefore);

            return;
        }
        $domain = $fill->to->getMainDomain();
        if ($domain === null || $fill->documentRootBefore === null) {
            return;
        }
        $domain->setDocumentRoot($fill->documentRootBefore);
        $domain->save();
        $this->serveDomain($domain);
    }

    /** The app port and routes from before the fill, and no route detected: an empty project has no application. */
    private function serveWithoutCopiedApp(ModelsUser $to, RoutingBefore $before): void
    {
        $to->setAppPort($before->appPort);
        $to->save();
        $before->dropCreatedRoutes();
        $before->serveAsBefore($this->system);
    }

    /** @param  list<string>  $unrestored */
    private function failFill(ModelsUser $to, \Throwable $e, array $unrestored): \RuntimeException
    {
        $error = $unrestored === []
            ? $e->getMessage()
            : $e->getMessage().' The project was not fully put back to empty (failed: '.implode(', ', $unrestored).').';
        $to->setDetails(['source' => null, 'error' => $error]);
        $to->save();

        return $unrestored === [] && $e instanceof \RuntimeException ? $e : new \RuntimeException($error, 0, $e);
    }

    /**
     * @param  list<array{database: string, name: string}>|null  $tables
     */
    private function preparePush(string $sourceUsername, string $targetUsername, bool $files, bool $databases, ?array $tables): PushAttempt
    {
        $from = ModelsUser::findByUsernameOrFail($sourceUsername);
        $to = ModelsUser::findByUsernameOrFail($targetUsername);
        self::assertCanPush($from, $to);
        self::assertPushCarriesSomething($from, $to, $files, $databases);
        self::assertTablesSelectSomething($tables);

        $targetSnapshot = ModelsUser::copiedDeploySnapshot($to->getDetails());
        if ($files) {
            $to->applyDeploySnapshotFrom($from);
            $to->save();
        }

        $push = $this->newPushAttempt($from, $to, $files, $databases, $tables, $targetSnapshot);
        $push->keptRollbacks = file_exists($push->rollbackDir) || is_link($push->rollbackDir);

        return $push;
    }

    /**
     * @param  list<array{database: string, name: string}>|null  $tables
     */
    private function newPushAttempt(
        ModelsUser $from,
        ModelsUser $to,
        bool $files,
        bool $databases,
        ?array $tables,
        array $targetSnapshot,
    ): PushAttempt {
        $fromProject = $this->system->project($from);
        $toProject = $this->system->project($to);
        $fromHome = rtrim($fromProject->homeDirPath(), '/');
        $toHome = rtrim($toProject->homeDirPath(), '/');

        return new PushAttempt(
            $from,
            $to,
            $files,
            $databases,
            $tables,
            $targetSnapshot,
            $fromProject,
            $toProject,
            $fromHome,
            $toHome,
            $this->system->pushRollbacksDirPath().'/'.$to->username,
            self::isDind($to),
            $this->homeSwap($toHome),
        );
    }

    /** A failed push's .pre-push aside, volume data or rollback dumps refuse the push; a stale .incoming is removed. */
    private function refuseUnfinishedPush(PushAttempt $push): void
    {
        if ($this->pathIsDirectoryAsRoot($push->prePushDir)) {
            throw new \RuntimeException(
                'Incomplete previous push (.pre-push present); refuse to continue.'
            );
        }

        if ($this->pathIsDirectoryAsRoot($push->volumeStagingDir)) {
            throw new \RuntimeException(
                'Incomplete previous push ('.CopyVolumes::STAGING.' present); refuse to continue.'
            );
        }

        if ($push->keptRollbacks) {
            throw new \RuntimeException(
                "A previous push left the target's database rollback dumps in the core container at {$push->rollbackDir}, "
                ."as it could not restore the target's databases from them. Once those databases are as they should be, "
                ."discard the dumps kept for {$push->to->username}, then push again."
            );
        }

        if ($this->pathIsDirectoryAsRoot($push->incomingDir)) {
            $this->runPushProcess(
                Privileged::files()->removeTree($push->incomingDir),
                'Failed to remove stale .incoming directory'
            );
        }
    }

    /** What is read or copied before either app is paused. */
    private function prepareWhileRunning(PushAttempt $push): void
    {
        if ($push->files) {
            $this->assertPushDiskSpace($push->fromProject, $push->fromHome, $push->toHome, $push->isDindDest);
        }

        $problems = $this->tablePrefixProblems($push->from, $push->to, $push->databases, $push->tables);
        if ($problems !== []) {
            throw new \RuntimeException($problems[0]['message'], 422);
        }
        $push->keptSite = $this->keptWordPress($push->from, $push->to, $push->isDindDest);
        $push->containerHosts = $push->isDindDest && $push->files && $push->databases
            ? $this->containerSiteCopy()->sourceHosts($push->from)
            : [];
        if ($push->files && $push->isDindDest) {
            $push->heldImage = $this->provideIncomingImagesWhileRunning($push->fromHome, $push->incomingDir, $push->toProject);
        }
    }

    private function copyPushDatabases(PushAttempt $push): void
    {
        if (! $push->databases) {
            return;
        }

        $push->result = $push->isDindDest
            ? $this->pushAppDatabase($push->from, $push->to, $push->rollbackDir, $push->rollbacks, $push->provisioned)
            : $this->pushClassicDatabases($push);
        $this->pushPgsqlDatabases($push);
    }

    /** A push of selected tables carries MySQL tables only; PostgreSQL databases are then left as they are. */
    private function pushPgsqlDatabases(PushAttempt $push): void
    {
        if ($push->replacesTables() || $push->from->pgsqlDatabases->isEmpty()) {
            return;
        }

        $this->prepareRollbackDir($push->rollbackDir);
        $push->result = $push->result->withWarnings(
            $this->pgsqlCopier()->pushInto($push->from, $push->to, $push->rollbackDir, $push->pgsqlRollbacks, $push->pgsqlCreated)
        );
    }

    private function pushClassicDatabases(PushAttempt $push): DatabaseCopyResult
    {
        $push->sourceChecksums = $this->readTableBaseline($push->from, $push->replacesTables() ? (array) $push->tables : null);
        if (! $push->replacesTables()) {
            return $this->pushDatabases($push->from, $push->to, $push->rollbackDir, $push->rollbacks, $push->createdDatabases);
        }

        $this->prepareRollbackDir($push->rollbackDir);
        $push->tableReplacement = $this->databaseCopier()->replaceTables($push->from, $push->to, (array) $push->tables, $push->rollbackDir);

        return $push->tableReplacement->result;
    }

    /**
     * The source's home and volumes copied into the target's .incoming, with the target's own values kept. A push into
     * a site ($intoTargetSite) stages the source's site directory under the name of the target's own.
     */
    private function stagePushedFiles(PushAttempt $push, bool $intoTargetSite = false): void
    {
        $this->runPushProcess(
            Privileged::files()->makeDirectories($push->incomingDir),
            'Failed to create .incoming directory'
        );
        $sourceEntry = $this->pushedSiteEntry($push);
        if ($sourceEntry === null) {
            $this->rsyncHomeIntoIncoming($push->fromHome, $push->incomingDir, $push->isDindDest);
        } else {
            $this->runPushProcess(
                Privileged::files()->mirror($push->fromHome.'/'.$sourceEntry, $push->incomingDir.'/'.$sourceEntry.'/'),
                'Failed to rsync source home into .incoming',
            );
        }
        $push->toProject->handStagedHomeToAccount($push->incomingDir);
        $stagedEntry = null;
        if ($push->isDindDest) {
            $this->keepTargetRunFileValues($push->from, $push->to, $push->toProject, $push->incomingDir, $push->provisioned);
        } elseif ($intoTargetSite && $sourceEntry !== null && ($targetEntry = self::sameSiteEntry($push->from, $push->to)) !== null) {
            if ($targetEntry !== $sourceEntry) {
                $this->moveAccountDirectory(rtrim($push->incomingDir, '/').'/'.$sourceEntry, rtrim($push->incomingDir, '/').'/'.$targetEntry);
            }
            $stagedEntry = $targetEntry;
        } else {
            $this->rebaseIncomingDocumentRoot($push->from, $push->to, $push->incomingDir);
        }
        if ($sourceEntry !== null) {
            $stagedEntry ??= trim(self::rebasedDocumentRoot('/'.$sourceEntry.'/', (string) $push->from->domain, (string) $push->to->domain), '/');
            $push->siteEntries = array_values(array_unique(array_filter(
                [$stagedEntry, OtherDomainRoots::siteEntry($push->to)],
                static fn (?string $entry): bool => $entry !== null && $entry !== '',
            )));
        }
        $push->volumesStaged = $push->isDindDest && $push->databases;
        $push->result = $push->result->withWarnings(
            $this->copyVolumesToIncoming($push->fromProject, $push->toProject, $push->incomingDir, $push->volumesStaged)
        );
        $this->refuseIncomingLinks($push->incomingDir);
    }

    /** The target's home and volumes go aside into .pre-push and the staged copy takes their place. */
    private function swapInPushedFiles(PushAttempt $push): void
    {
        if ($push->keptSite !== null && str_starts_with($push->keptSite->install->dir, $push->toHome.'/')) {
            $staged = $push->incomingDir.substr($push->keptSite->install->dir, strlen($push->toHome));
            $push->heldIncoming = $this->pathIsDirectoryAsRoot($staged) && $this->holdWordPressForPush($push, $staged);
        }
        $push->homeSwap->swap(
            $push->incomingDir,
            $push->prePushDir,
            self::PUSH_SWAP_SKIP_ENTRIES,
            'push swap',
            $push->isDindDest ? [] : [...OtherDomainRoots::entries($push->to), LiteSpeedPhpCookieIsolation::FILENAME],
            $push->siteEntries,
        );
        $push->volumesSwapStarted = true;
        $push->toProject->copyVolumesForClone()?->swapIncomingVolumes();
        $push->toProject->fixPermissions();
        if ($push->keptSite !== null) {
            $this->keepTargetConfig($push->to, $push->keptSite, $push->toHome, $push->prePushDir);
        }
        if (! $push->isDindDest) {
            $this->keepTargetDomainDirectives($push);
        }
    }

    /** A domain's PHP settings are the target project's own configuration, not files a push brings or takes away. */
    private function keepTargetDomainDirectives(PushAttempt $push): void
    {
        $uid = $push->to->getUid();
        $gid = $push->to->getGid();
        if ($uid === null || $gid === null) {
            return;
        }

        $kept = $push->homeSwap->keptEntries();
        foreach ($push->toProject->php()->domainDirectiveRelativePaths() as $relative) {
            // A directory the swap left in place still holds its own settings.
            if (in_array(explode('/', ltrim($relative, '/'))[0], $kept, true)) {
                continue;
            }
            $path = $push->toHome.'/'.ltrim($relative, '/');
            if (! $this->pathIsDirectoryAsRoot(dirname($path))) {
                continue;
            }

            $aside = $push->prePushDir.'/'.ltrim($relative, '/');
            $this->runPushProcess(
                $this->pathExistsAsRoot($aside)
                    ? Privileged::account()->copyReplacingAsAccount($uid, $gid, $aside, $path)
                    : Privileged::accountFiles($uid, $gid)->removeIfExists($path),
                "Failed to keep the target's domain PHP settings",
            );
        }
    }

    private function startPushedTarget(PushAttempt $push): void
    {
        $this->writePushJournal($push, applied: true);
        if ($push->keptSite !== null && $push->databases) {
            // Read again: the domain may have changed while the files and databases were copied.
            $this->siteCopy()->afterPushedDatabase(
                $push->to->fresh() ?? $push->to,
                $push->keptSite,
                self::tablesOnTarget($push->tableReplacement, $push->tables),
            );
        }
        if ($push->files ? $push->heldIncoming : $push->heldLive) {
            $this->releaseWordPressAfterPush($push);
        }
        $this->pointPushedFilesAtTarget($push);

        $this->startTargetAfterPush($push->to, $push->toProject);
        $push->targetStarted = true;

        $this->resumeBoth($push->fromProject, $push->toProject);
        $this->pointContainerWordPressAtItself($push->to, $push->containerHosts);
        $this->refuseTargetNotRunning($push->toProject);
    }

    /** A container target's pushed files name its own application database login, MySQL and PostgreSQL databases again, where they named the source's. */
    private function pointPushedFilesAtTarget(PushAttempt $push): void
    {
        if (! $push->files || ! $push->isDindDest) {
            return;
        }
        $push->toProject->repointCopiedAppFiles($push->from);
        $logins = $this->copiedDatabaseLogins()->forPush($push->from, $push->to, self::pushedDatabaseNames($push->from, $push->to));
        $push->loginRenames = $logins['names'];
        $push->result = $push->result->withWarnings([
            ...$logins['warnings'],
            ...$this->copiedDatabaseLogins()->renameInFiles($push->toProject, $logins['names'], $push->from->username),
        ]);
    }

    /**
     * Until the rewrite puts the target's addresses back, its WordPress would serve pages naming the source's host, so it
     * answers WordPress's maintenance 503; one already in maintenance is left as it is.
     *
     * @return bool whether this push put it there
     */
    private function holdWordPressForPush(PushAttempt $push, ?string $dir): bool
    {
        if ($dir === null || $push->keptSite === null || ! $push->databases) {
            return false;
        }
        $path = $dir.'/'.self::WORDPRESS_MAINTENANCE_FILE;
        if ($this->pathExistsAsRoot($path)) {
            return false;
        }
        $temporary = tempnam(sys_get_temp_dir(), 'pa-maintenance-');
        if ($temporary === false || file_put_contents($temporary, '<?php $upgrading = '.(time() + self::WORDPRESS_HOLD_SECONDS).';') === false) {
            throw new \RuntimeException("Failed to put the target's WordPress in maintenance for the push");
        }
        [$uid, $gid] = $push->to->linuxIds();
        try {
            $this->runPushProcess(
                Privileged::accountFiles($uid, $gid)->writeFrom($temporary, $path, '644'),
                "Failed to put the target's WordPress in maintenance for the push",
            );
        } finally {
            @unlink($temporary);
        }

        return true;
    }

    private function releaseWordPressAfterPush(PushAttempt $push, bool $bestEffort = false): void
    {
        if ($push->keptSite === null) {
            return;
        }
        [$uid, $gid] = $push->to->linuxIds();
        try {
            $this->runPushProcess(
                Privileged::accountFiles($uid, $gid)->removeIfExists($push->keptSite->install->dir.'/'.self::WORDPRESS_MAINTENANCE_FILE),
                "Failed to take the target's WordPress out of maintenance",
            );
        } catch (\Throwable $e) {
            if (! $bestEffort) {
                throw $e;
            }
            Log::warning("Push into {$push->to->username}: {$e->getMessage()}");
        }
    }

    /** A pushed app that crash-loops, stopped or never listens failed to start, as one `up` refused did. */
    private function refuseTargetNotRunning(Project $toProject): void
    {
        $failure = $toProject->startedAppFailure();
        if ($failure !== null) {
            throw new \RuntimeException("The pushed application did not start: {$failure}");
        }
    }

    /**
     * Undo what the push changed, in the reverse of the order it was done, and
     * answer the error the push fails with.
     */
    private function rollBackPush(PushAttempt $push, \Throwable $e): \RuntimeException
    {
        $unrestored = $this->undoPush($push, $e);
        $this->cleanupIncomingDir($push->incomingDir);
        $this->resumeBoth($push->fromProject, $push->toProject);
        if ($push->unrestoredData === [] && ! $push->keptRollbacks) {
            $this->removeRollbackDir($push->rollbackDir);
        }
        $this->closePushJournal($push);

        return $this->failPush($push->to, $e, $unrestored, $push->rollbackDir);
    }

    /**
     * @return list<string> every step that could not be undone
     */
    private function undoPush(PushAttempt $push, \Throwable $e): array
    {
        $restoreFiles = $push->homeSwap->hasStarted() || $push->volumesSwapStarted;
        $files = $restoreFiles ? $this->restorePushedFiles($push) : $this->restorePushedVolumes($push);
        $push->unrestoredData = [
            ...$this->restorePushTables($e, $push->to, $push->tableReplacement),
            ...$this->restorePushDatabases($push->rollbacks, $push->createdDatabases, $push->from, $push->to),
            ...$this->pgsqlCopier()->restorePush($push->pgsqlRollbacks, $push->pgsqlCreated, $push->to),
        ];

        return [
            ...$files,
            ...$push->unrestoredData,
            ...$this->removeProvisionedAppDatabase($push->provisioned, $push->to),
            ...$this->restoreTargetSnapshot($push->to, $push->targetSnapshot),
            ...$this->putBackHeldImage($push->heldImage),
            ...($restoreFiles || $push->targetStarted ? $this->restartTargetAfterRollback($push->to, $push->toProject) : []),
        ];
    }

    private function commitPush(PushAttempt $push): DatabaseCopyResult
    {
        $this->releaseHeldImage($push->heldImage);
        $result = $push->result->withWarnings(
            $this->cleanupPushSuccess($push->toProject, $push->prePushDir, $push->incomingDir, $push->rollbackDir)
        );
        if ($push->files && $push->isDindDest) {
            $push->toProject->adoptCopiedEnvVars($push->from);
            $push->toProject->renameDatabaseLoginsInEnvVars($push->loginRenames);
        }
        $this->recordTableBaseline($push->from, $push->to, $push->sourceChecksums, replace: ! $push->replacesTables());
        $this->markPushCompleted($push->to);
        $this->closePushJournal($push);

        return $result;
    }

    /** A container target's swap, volumes and image are not settled from a journal, so only a classic home keeps one. */
    private function openPushJournal(PushAttempt $push): void
    {
        if ($push->isDindDest) {
            return;
        }
        $this->writePushJournal($push, applied: false);
        $push->journaled = true;
    }

    /** $applied: the target's files and databases are the pushed ones, and only its addresses and start remain. */
    private function writePushJournal(PushAttempt $push, bool $applied): void
    {
        if (! $push->journaled && $applied) {
            return;
        }
        $kept = $push->keptSite;
        PushJournal::write(PushJournal::pathFor($push->rollbackDir), [
            'source' => $push->from->username,
            'databases' => $push->databases,
            'tables' => $push->replacesTables(),
            'pgsql' => $push->databases && ! $push->replacesTables() && ! $push->from->pgsqlDatabases->isEmpty(),
            'target_snapshot' => $push->targetSnapshot,
            'applied' => $applied,
            'rewrite_tables' => $applied ? self::tablesOnTarget($push->tableReplacement, $push->tables) : null,
            'kept' => $kept === null ? null : [
                'dir' => $kept->install->dir,
                'config' => $kept->install->configPath,
                'home' => $kept->home,
                'siteurl' => $kept->siteUrl,
                'blog_public' => $kept->blogPublic,
                'source_hosts' => $kept->sourceHosts,
                'domain' => $kept->domain,
            ],
        ]);
    }

    private function closePushJournal(PushAttempt $push): void
    {
        if ($push->journaled) {
            PushJournal::remove(PushJournal::pathFor($push->rollbackDir));
        }
    }

    /**
     * Finishes a dead push that had its files and databases in place, or restores the target's databases of one that had
     * not swapped its files in yet; anything else is left for its leftovers to refuse the next push.
     *
     * @return 'completed'|'rolled_back'|null
     */
    public function settleInterruptedPush(string $targetUsername): ?string
    {
        $to = ModelsUser::findByUsername($targetUsername);
        $rollbackDir = $this->system->pushRollbacksDirPath().'/'.$targetUsername;
        $journal = $to === null ? null : PushJournal::read(PushJournal::pathFor($rollbackDir));
        $from = is_string($journal['source'] ?? null) ? ModelsUser::findByUsername($journal['source']) : null;
        if ($to === null || $journal === null || $from === null) {
            return null;
        }

        try {
            $settled = ($journal['applied'] ?? false) === true
                ? $this->finishInterruptedPush($from, $to, $journal, $rollbackDir)
                : $this->rollBackInterruptedPush($from, $to, $journal, $rollbackDir);
        } catch (\Throwable $e) {
            Log::warning("Could not settle the interrupted push into {$targetUsername}: ".$e->getMessage());

            return null;
        }
        if ($settled !== null) {
            PushJournal::remove(PushJournal::pathFor($rollbackDir));
        }

        return $settled;
    }

    /**
     * @param  array<string, mixed>  $journal
     * @return 'completed'
     */
    private function finishInterruptedPush(ModelsUser $from, ModelsUser $to, array $journal, string $rollbackDir): string
    {
        $kept = is_array($journal['kept'] ?? null) ? $journal['kept'] : null;
        if ($kept !== null && ($journal['databases'] ?? false) === true) {
            $this->siteCopy()->afterPushedDatabase($to, new KeptSite(
                new Install((string) $kept['dir'], (string) $kept['config']),
                (string) $kept['home'],
                (string) $kept['siteurl'],
                (string) $kept['blog_public'],
                array_values(array_map('strval', (array) $kept['source_hosts'])),
                (string) $kept['domain'],
            ), is_array($journal['rewrite_tables'] ?? null) ? $journal['rewrite_tables'] : null);
        }
        $fromProject = $this->system->project($from);
        $toProject = $this->system->project($to);
        $toHome = rtrim($toProject->homeDirPath(), '/');
        $this->startTargetAfterPush($to, $toProject);
        $this->resumeBoth($fromProject, $toProject);
        $this->cleanupPushSuccess($toProject, $toHome.'/.pre-push', $toHome.'/.incoming', $rollbackDir);
        $this->markPushCompleted($to);

        return 'completed';
    }

    /**
     * Only whole MySQL databases are put back, from the dumps that finished: a dump cut short was of a database the
     * push had not replaced yet. Files the push had not swapped in yet were never the target's.
     *
     * @param  array<string, mixed>  $journal
     * @return 'rolled_back'|null
     */
    private function rollBackInterruptedPush(ModelsUser $from, ModelsUser $to, array $journal, string $rollbackDir): ?string
    {
        $toProject = $this->system->project($to);
        $toHome = rtrim($toProject->homeDirPath(), '/');
        if (($journal['tables'] ?? true) !== false || ($journal['pgsql'] ?? true) !== false
            || $this->pathIsDirectoryAsRoot($toHome.'/.pre-push')) {
            return null;
        }
        $dumps = $this->interruptedPushDumps($to, $rollbackDir);
        if ($dumps === null) {
            return null;
        }
        foreach ($dumps as $database => $dump) {
            if ($this->databaseCopier()->isCompleteRollback($dump)) {
                $this->databaseCopier()->restoreRollback($to, $database, $dump);
            }
        }
        $this->restoreTargetSnapshot($to, is_array($journal['target_snapshot'] ?? null) ? $journal['target_snapshot'] : []);
        $this->cleanupIncomingDir($toHome.'/.incoming');
        $this->resumeBoth($this->system->project($from), $toProject);
        $this->removeRollbackDir($rollbackDir);

        return 'rolled_back';
    }

    /**
     * @return array<string, string>|null database => dump; null when the directory holds anything but dumps of the
     *                                    target's own databases
     */
    private function interruptedPushDumps(ModelsUser $to, string $rollbackDir): ?array
    {
        if (is_link($rollbackDir)) {
            return null;
        }
        if (! is_dir($rollbackDir)) {
            return [];
        }
        $owned = $to->mysqlDatabases()->pluck('database')->all();
        $dumps = [];
        foreach (array_diff((array) scandir($rollbackDir), ['.', '..']) as $name) {
            $database = substr((string) $name, 0, -strlen('.sql.gz'));
            $path = DatabaseCopier::rollbackPath($rollbackDir, $database);
            if (! str_ends_with((string) $name, '.sql.gz') || ! in_array($database, $owned, true) || ! is_file($path) || is_link($path)) {
                return null;
            }
            $dumps[$database] = $path;
        }

        return $dumps;
    }

    /**
     * Put back the stopped target's volumes and home from their pre-push copies, each whether or not the other could
     * be. What could not be put back is kept and named, to be restored by hand.
     *
     * @return list<string> every step that could not be undone
     */
    private function restorePushedFiles(PushAttempt $push): array
    {
        $this->pauseAppForCopy($push->toProject);

        return [...$this->restorePushedVolumes($push), ...$this->restorePushedHome($push)];
    }

    /**
     * The volumes the push swapped put back and what it only staged dropped; its staging stays when any could not be.
     *
     * @return list<string>
     */
    private function restorePushedVolumes(PushAttempt $push): array
    {
        if (! $push->volumesStaged) {
            return [];
        }
        try {
            $push->toProject->copyVolumesForClone()?->restoreVolumeBackups();
        } catch (\Throwable $rollbackError) {
            Log::error('Push volume rollback failed', [
                'staging' => $push->volumeStagingDir,
                'exception' => $rollbackError->getMessage(),
            ]);

            return ["restoring the volumes (their data before the push is kept in {$push->volumeStagingDir})"];
        }

        return [];
    }

    /**
     * The aside goes only once the home is back.
     *
     * @return list<string>
     */
    private function restorePushedHome(PushAttempt $push): array
    {
        try {
            $push->homeSwap->undo($push->incomingDir, $push->prePushDir, 'push');
            $this->cleanupPath($push->prePushDir);
            $push->toProject->fixPermissions();
        } catch (\Throwable $rollbackError) {
            Log::error('Push file rollback failed', [
                'pre_push' => $push->prePushDir,
                'exception' => $rollbackError->getMessage(),
            ]);

            return ["restoring the files (the previous home is kept in {$push->prePushDir})"];
        }

        return [];
    }

    /**
     * The target's own deploy fields back, so it starts its restored files the way it was deployed
     * and names its own commit and branch again.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<string> every step that could not be undone
     */
    private function restoreTargetSnapshot(ModelsUser $to, array $snapshot): array
    {
        try {
            $to->restoreDeploySnapshot($snapshot);
            $to->save();
        } catch (\Throwable $restoreError) {
            Log::error('Restoring the target\'s deploy settings after a failed push failed', [
                'username' => $to->username,
                'exception' => $restoreError->getMessage(),
            ]);

            return ['restoring the deploy settings'];
        }

        return [];
    }

    /**
     * The target's own image back under the tag the push built again, before the target starts: on that tag it would
     * start the pushed code. A holding tag that cannot be dropped afterwards is only logged.
     *
     * @return list<string> every step that could not be undone
     */
    private function putBackHeldImage(?HeldImage $heldImage): array
    {
        try {
            $heldImage?->putBack();
        } catch (\Throwable $e) {
            Log::error('Putting the target\'s image back after a failed push failed', [
                'holding_tag' => $heldImage?->holdingTag(),
                'exception' => $e->getMessage(),
            ]);

            return ["putting the target's image back (it is kept as {$heldImage?->holdingTag()})"];
        }
        $this->releaseHeldImage($heldImage);

        return [];
    }

    private function releaseHeldImage(?HeldImage $heldImage): void
    {
        try {
            $heldImage?->release();
        } catch (\Throwable $e) {
            Log::warning('Could not remove the image a push held aside', [
                'holding_tag' => $heldImage?->holdingTag(),
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Start the target again on its restored files and databases, in new containers: one kept would still mount the
     * pushed files and volumes the rollback removed, or stay stopped where it crashed on the pushed database.
     *
     * @return list<string> every step that could not be undone
     */
    private function restartTargetAfterRollback(ModelsUser $to, Project $toProject): array
    {
        try {
            $this->startTargetAfterPush($to, $toProject, recreate: true);
        } catch (\Throwable $startError) {
            Log::error('Starting the target after a push rollback failed', [
                'username' => $to->username,
                'exception' => $startError->getMessage(),
            ]);

            return ['starting the target again'];
        }

        return [];
    }

    /**
     * The pushed tables under the target's database names, or null when whole
     * databases were pushed.
     *
     * @param  list<array{database: string, name: string}>|null  $tables
     * @return list<array{database: string, name: string}>|null
     */
    private static function tablesOnTarget(?TableReplacement $replacement, ?array $tables): ?array
    {
        if ($replacement === null || $tables === null) {
            return null;
        }
        $databases = $replacement->result->databases;

        return array_map(
            static fn (array $table): array => [
                'database' => $databases[$table['database']] ?? $table['database'],
                'name' => $table['name'],
            ],
            $tables,
        );
    }

    /**
     * @return list<string> every step that could not be undone
     */
    private function restorePushTables(\Throwable $e, ModelsUser $to, ?TableReplacement $replacement): array
    {
        if ($replacement !== null) {
            return $this->databaseCopier()->restoreTables($to, $replacement);
        }

        return $e instanceof RollbackIncompleteException ? $e->failures : [];
    }

    /**
     * A push whose rollback failed keeps its dumps, and its error says where
     * they are and what was not restored, so the target can be restored by hand.
     *
     * @param  list<string>  $unrestored
     */
    private function failPush(ModelsUser $to, \Throwable $e, array $unrestored, string $rollbackDir): \RuntimeException
    {
        if ($unrestored !== []) {
            $error = $e->getMessage().' The target was not fully restored (failed: '.implode(', ', $unrestored)
                .')'.(is_dir($rollbackDir) ? "; its rollback dumps are kept in the core container at {$rollbackDir}." : '.');
            $this->markPushFailed($to, $error);

            return new \RuntimeException($error, 0, $e);
        }

        $details = $to->getDetails();
        if (($details['async_status']['push'] ?? null) !== 'failed') {
            $this->markPushFailed($to, $e->getMessage());
        }

        return $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
    }

    /**
     * The target's own databases, each replaced with the source's data under its rollback dump; a source database the
     * target does not own is created.
     *
     * @param  array<string, string>  $rollbacks  destination database => rollback dump
     * @param  list<string>  $created
     */
    private function pushDatabases(ModelsUser $from, ModelsUser $to, string $rollbackDir, array &$rollbacks, array &$created): DatabaseCopyResult
    {
        $copier = $this->databaseCopier();
        $userMap = AccountMap::between($from, $to);
        $owned = $to->mysqlDatabases()->pluck('database')->all();

        if ($from->mysqlDatabases->isEmpty()) {
            return new DatabaseCopyResult;
        }

        $destinations = self::pushedDatabaseNames($from, $to);
        $accounts = [];
        foreach ($from->mysqlDatabases as $row) {
            $dest = $destinations[$row->database];
            if (in_array($dest, $owned, true)) {
                $accounts[$dest] = $this->system->mysql()->importAccount($to, $dest);
            }
        }

        $this->prepareRollbackDir($rollbackDir);

        $databases = [];
        $warnings = [];
        foreach ($from->mysqlDatabases as $row) {
            $source = $row->database;
            $dest = $destinations[$source];
            if (in_array($dest, $owned, true)) {
                $this->replacePushedDatabase($copier, $accounts[$dest], $to, $source, $dest, $rollbackDir, $rollbacks);
            } else {
                array_push($warnings, ...$this->createPushedDatabase($copier, $userMap, $to, $source, $dest, $created));
            }
            $databases[$source] = $dest;
        }

        return new DatabaseCopyResult($databases, warnings: $warnings);
    }

    /**
     * The target database each source database is pushed into: the one under the name mapped onto the target's prefix,
     * or the one the engine renamed that name to, which the target's site runs on. A renamed database another source
     * database maps onto by its own name stays that one's.
     *
     * @return array<string, string> source database => target database
     */
    private static function pushedDatabaseNames(ModelsUser $from, ModelsUser $to): array
    {
        $sourcePrefix = $from->getMysqlPrefix();
        $targetPrefix = $to->getMysqlPrefix();
        $mapped = [];
        foreach ($from->mysqlDatabases as $row) {
            $mapped[$row->database] = DatabaseCopier::mapName($row->database, $sourcePrefix, $targetPrefix);
        }

        /** @var list<MysqlDatabase> $rows */
        $rows = $to->mysqlDatabases()->get()->all();

        return RenamedNames::follow($mapped, $rows, 'database');
    }

    /**
     * The rollback is recorded only once its dump is complete, so a failed dump is never replayed into a target it did
     * not touch.
     *
     * @param  array<string, string>  $rollbacks
     */
    private function replacePushedDatabase(
        DatabaseCopier $copier,
        ImportAccount $account,
        ModelsUser $to,
        string $source,
        string $dest,
        string $rollbackDir,
        array &$rollbacks,
    ): void {
        $rollbacks[$dest] = $copier->dumpRollback($dest, $rollbackDir);
        $copier->replaceDatabase($source, $dest, $rollbacks[$dest], $to, $account);
    }

    /**
     * The target users the source users map to get the grants those had on the created database, before it is
     * loaded as the one of them granted on it.
     *
     * @param  list<string>  $created
     * @return list<string>
     */
    private function createPushedDatabase(
        DatabaseCopier $copier,
        AccountMap $userMap,
        ModelsUser $to,
        string $source,
        string $dest,
        array &$created,
    ): array {
        $copier->createTargetDatabase($to, $dest);
        $created[] = $dest;
        $warnings = $copier->grantCreatedDatabase($source, $dest, $userMap);
        $copier->copyInto($source, $dest, $this->system->mysql()->importAccount($to, $dest));

        return $warnings;
    }

    /**
     * @param  array<string, string>  $rollbacks
     * @param  list<string>  $created
     * @return list<string> every step that could not be undone
     */
    private function restorePushDatabases(array $rollbacks, array $created, ModelsUser $from, ModelsUser $to): array
    {
        $failures = [];
        foreach ($rollbacks as $database => $dump) {
            try {
                $this->databaseCopier()->restoreRollback($to, $database, $dump);
            } catch (\Throwable $e) {
                $failures[] = "restoring database '{$database}'";
                Log::warning("Push rollback failed for database '{$database}': ".$e->getMessage());
            }
        }

        foreach ($created as $database) {
            try {
                $this->databaseCopier()->dropCreatedDatabase($database, AccountMap::between($from, $to));
                $to->mysqlDatabases()->where('database', $database)->delete();
            } catch (\Throwable $e) {
                $failures[] = "dropping created database '{$database}'";
                Log::warning("Push cleanup failed for database '{$database}': ".$e->getMessage());
            }
        }

        return $failures;
    }

    /**
     * @return list<string> every step that could not be undone
     */
    private function removeProvisionedAppDatabase(?ProvisionedAppDatabase $provisioned, ModelsUser $to): array
    {
        if ($provisioned === null) {
            return [];
        }

        try {
            $provisioned->remove($to);
        } catch (\Throwable $e) {
            Log::warning("Push cleanup failed for application database '{$provisioned->name}': ".$e->getMessage());

            return ["removing the application database '{$provisioned->name}' and its user"];
        }

        return [];
    }

    private function startTargetAfterPush(ModelsUser $to, Project $toProject, bool $recreate = false): void
    {
        if (($to->hasGitProject() || $to->getTemplate() === 'dind') && $toProject->hasUserApp()) {
            $start = $toProject->startUserApp($recreate);
            if (($start['exit_code'] ?? 1) !== 0) {
                $output = trim(($start['stderr'] ?? '').' '.($start['stdout'] ?? ''));
                throw new \RuntimeException(
                    $output !== '' ? $output : 'Failed to start target application after push.'
                );
            }

            return;
        }

        $toProject->start();
    }

    /**
     * A first copy of the source's home and the images its run file names reach the target while both apps run, as a
     * Railpack build or base image transfer takes minutes; the copy once both are stopped moves only what changed.
     */
    private function provideIncomingImagesWhileRunning(string $fromHome, string $incomingDir, Project $toProject): ?HeldImage
    {
        $this->runPushProcess(
            Privileged::files()->makeDirectories($incomingDir),
            'Failed to create .incoming directory'
        );
        $this->rsyncHomeIntoIncoming($fromHome, $incomingDir, isDindDest: true, sourceRunning: true);
        $toProject->handStagedHomeToAccount($incomingDir);
        $heldImage = $toProject->holdCopiedImage(self::incomingRunFile($incomingDir));
        $toProject->provideCopiedImages(self::incomingRunFile($incomingDir));

        return $heldImage;
    }

    /**
     * The source home entry a push into a classic home carries: the main site's own directory, so the target keeps its
     * other domains' document roots and every other file in its home. Null stages the whole home, as for a container
     * project or a site served from the home itself (or one whose directory is missing).
     */
    private function pushedSiteEntry(PushAttempt $push): ?string
    {
        if ($push->isDindDest) {
            return null;
        }
        $entry = OtherDomainRoots::siteEntry($push->from);

        return $entry !== null && $this->pathIsDirectoryAsRoot($push->fromHome.'/'.$entry) ? $entry : null;
    }

    private function rsyncHomeIntoIncoming(
        string $fromHome,
        string $incomingDir,
        bool $isDindDest,
        bool $sourceRunning = false,
    ): void {
        $excluded = ['.incoming', '.pre-push', CopyVolumes::STAGING, ...($isDindDest ? ['docker/'] : [])];

        $this->runPushProcess(
            Privileged::files()->mirrorExcluding($fromHome, $incomingDir, $excluded),
            'Failed to rsync source home into .incoming',
            $sourceRunning ? [Project::RSYNC_VANISHED_FILES] : [],
        );
    }

    /**
     * @return list<string> a warning for each anonymous volume with data left out
     */
    private function copyVolumesToIncoming(
        Project $fromProject,
        Project $toProject,
        string $incomingDir,
        bool $copyVolumes,
    ): array {
        if (! $copyVolumes) {
            return [];
        }

        $incomingProject = rtrim($incomingDir, '/').'/project';
        $this->prepareVolumes($toProject, $incomingProject);

        $sourceVolumeDataCount = $this->countVolumeDataDirs($fromProject);
        $copiedVolumes = $toProject->copyVolumeDataToIncoming($fromProject);

        if ($sourceVolumeDataCount > 0 && $copiedVolumes === 0) {
            throw new \RuntimeException(
                'Failed to copy DinD volume data from source (0 volumes copied).'
            );
        }

        if ($sourceVolumeDataCount > 0 && $copiedVolumes !== $sourceVolumeDataCount) {
            throw new \RuntimeException(
                "Failed to copy DinD volume data from source ({$copiedVolumes} of {$sourceVolumeDataCount} volumes copied)."
            );
        }

        return $fromProject->anonymousVolumeWarnings();
    }

    /**
     * The home entry of the target's site when both main sites sit at the same path inside their own entry
     * (~/<entry>/public_html): the source's site directory goes there. The entries are read from the document roots, not
     * the domains: a main domain rename keeps the directory, so a renamed project's domain names neither entry, and a
     * site staged under it would leave the target's document root (and its wp-config.php) without a directory.
     */
    private static function sameSiteEntry(ModelsUser $from, ModelsUser $to): ?string
    {
        $sourceEntry = OtherDomainRoots::siteEntry($from);
        $targetEntry = OtherDomainRoots::siteEntry($to);
        if ($sourceEntry === null || $targetEntry === null) {
            return null;
        }
        $below = static fn (ModelsUser $user, string $entry): string => substr(trim(self::sourceDocumentRoot($user), '/'), strlen($entry));

        return $below($from, $sourceEntry) === $below($to, $targetEntry) ? $targetEntry : null;
    }

    private function rebaseIncomingDocumentRoot(ModelsUser $from, ModelsUser $to, string $incomingDir): void
    {
        if (! str_starts_with(self::sourceDocumentRoot($from), "/{$from->domain}/")) {
            return;
        }

        $this->moveAccountDirectory(
            rtrim($incomingDir, '/').'/'.$from->domain,
            rtrim($incomingDir, '/').'/'.$to->domain,
        );
    }

    private function rebaseDocumentRoot(
        Project $destProject,
        ModelsUser $source,
        ModelsUser $dest,
        DomainModel $domain,
    ): void {
        $this->rebaseDocumentRootFrom($destProject, self::sourceDocumentRoot($source), (string) $source->domain, $dest, $domain);
    }

    private function rebaseDocumentRootFrom(
        Project $destProject,
        string $sourceRoot,
        string $sourceDomain,
        ModelsUser $dest,
        DomainModel $domain,
    ): void {
        $rebased = self::rebasedDocumentRoot($sourceRoot, $sourceDomain, $dest->domain);

        if ($rebased !== $sourceRoot) {
            $home = rtrim($destProject->homeDirPath(), '/');
            $this->moveAccountDirectoryOverWebserverCache($home.'/'.$sourceDomain, $home.'/'.$dest->domain);
            $destProject->fixPermissions();
        }

        $domain->setDocumentRoot($rebased);
        $domain->save();
    }

    private static function sourceDocumentRoot(ModelsUser $user): string
    {
        return $user->getMainDomain()?->getDocumentRoot() ?? "/{$user->domain}/public_html";
    }

    public static function rebasedDocumentRoot(string $documentRoot, string $sourceDomain, string $destDomain): string
    {
        $prefix = "/{$sourceDomain}/";
        if (! str_starts_with($documentRoot, $prefix)) {
            return $documentRoot;
        }

        return "/{$destDomain}/".substr($documentRoot, strlen($prefix));
    }

    /**
     * Move one directory inside an account home, as root and without following a symlink the source account planted:
     * -T, plus a refusal when either end is a link or the destination already exists.
     */
    public function moveAccountDirectory(string $from, string $to): void
    {
        if (! $this->pathExistsAsRoot($from) && ! $this->pathIsSymlinkAsRoot($from)) {
            return;
        }

        if ($this->pathIsSymlinkAsRoot($from) || ! $this->pathIsDirectoryAsRoot($from)) {
            throw new \RuntimeException("Refusing to move '{$from}': it is not a directory.");
        }

        if ($this->pathExistsAsRoot($to) || $this->pathIsSymlinkAsRoot($to)) {
            throw new \RuntimeException("Refusing to move over existing '{$to}'.");
        }

        $this->runPushProcess(Privileged::files()->rename($from, $to), "Failed to move '{$from}' to '{$to}'");
    }

    /**
     * {@see moveAccountDirectory()} to the directory of a domain whose vhost is already live. The webserver creates
     * that directory's cache (LiteSpeed's .lscache, owned by nobody) whenever it likes, and a vhost render of any
     * domain write fills the directory with its placeholder page, so either could appear between the check and the
     * move, which then refused or failed and left a restore half done. A destination that holds nothing but those is
     * removed and the move tried again; one with anything else is still refused.
     */
    public function moveAccountDirectoryOverWebserverCache(string $from, string $to): void
    {
        for ($attempt = 1; ; $attempt++) {
            if ($this->holdsNothingOfASite($to)) {
                $this->runPushProcess(Privileged::files()->removeTree($to), "Failed to remove the placeholder at '{$to}'");
            }
            try {
                $this->moveAccountDirectory($from, $to);

                return;
            } catch (\RuntimeException $e) {
                if ($attempt >= self::CACHE_MOVE_ATTEMPTS || ! $this->holdsNothingOfASite($to)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * A real directory, not a link, whose files are all the webserver's own cache or the placeholder page; one with
     * only folders, or nothing, counts too.
     */
    private function holdsNothingOfASite(string $path): bool
    {
        if ($this->pathIsSymlinkAsRoot($path) || ! $this->pathIsDirectoryAsRoot($path)) {
            return false;
        }
        $list = $this->system->runProcess(Privileged::files()->relativeFilePaths($path));
        if (! $list->isSuccessful()) {
            return false;
        }
        foreach (preg_split('/\R/', $list->getOutput()) ?: [] as $file) {
            $file = trim($file);
            if ($file !== ''
                && array_intersect(explode('/', $file), self::WEBSERVER_CACHE_ENTRIES) === []
                && ! in_array($file, self::PLACEHOLDER_PAGES, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /** A real directory, not a link, whose entries are all the webserver's own cache; an empty one counts too. */
    private function holdsOnlyWebserverCache(string $path): bool
    {
        if ($this->pathIsSymlinkAsRoot($path) || ! $this->pathIsDirectoryAsRoot($path)) {
            return false;
        }
        $names = $this->allNamesAsRoot($path);

        return $names !== null && array_diff($names, self::WEBSERVER_CACHE_ENTRIES) === [];
    }

    /**
     * A deleted project's home that holds nothing but its domains' webserver caches goes: the webserver writes a cache
     * into a domain's directory while the vhost is still loaded, so one written after the home was removed made the
     * home again, and the name stayed refused for good. Anything else in it, or a link, keeps it.
     *
     * @return bool whether the home was removed
     */
    public function removeHomeHoldingOnlyWebserverCache(string $home): bool
    {
        if ($this->pathIsSymlinkAsRoot($home) || ! $this->pathIsDirectoryAsRoot($home)) {
            return false;
        }
        $names = $this->allNamesAsRoot($home);
        if ($names === null) {
            return false;
        }
        foreach ($names as $name) {
            if (! $this->holdsOnlyWebserverCache($home.'/'.$name)) {
                return false;
            }
        }
        $this->runPushProcess(Privileged::files()->removeTree($home), "Failed to remove '{$home}'");

        return true;
    }

    /** @return list<string>|null every entry of $dir, hidden ones too; null when it cannot be listed */
    private function allNamesAsRoot(string $dir): ?array
    {
        $list = $this->system->runProcess(Privileged::files()->listAllNames($dir));
        if (! $list->isSuccessful()) {
            return null;
        }

        return array_values(array_filter(array_map('trim', preg_split('/\R/', $list->getOutput()) ?: []), static fn (string $name): bool => $name !== ''));
    }

    public static function isDind(ModelsUser $user): bool
    {
        return $user->hasGitProject() || $user->getTemplate() === 'dind';
    }

    /**
     * The target keeps its own wp-config.php, with its database and salts, over the pushed one. Copied as the target
     * account, so a link in either tree reaches nothing the account could not.
     */
    private function keepTargetConfig(ModelsUser $to, KeptSite $kept, string $toHome, string $prePushDir): void
    {
        $config = $kept->install->configPath;
        if (! str_starts_with($config, $toHome.'/')) {
            throw new \RuntimeException("The target's wp-config.php is outside its home: {$config}");
        }
        $relative = substr($config, strlen($toHome) + 1);

        [$uid, $gid] = $to->linuxIds();
        $this->runPushProcess(
            Privileged::account()->copyReplacingAsAccount($uid, $gid, $prePushDir.'/'.$relative, $config),
            "Failed to keep the target's wp-config.php",
        );
    }

    /**
     * A whole-database push into a WordPress whose $table_prefix is not the source's, refused before anything is copied.
     *
     * @param  array<int, mixed>|null  $tables
     * @return list<array{field: string, code: string, message: string}>
     */
    public function tablePrefixProblems(ModelsUser $from, ModelsUser $to, bool $databases, ?array $tables): array
    {
        if (! $databases || $tables !== null || self::isDind($to)) {
            return [];
        }
        $targetInstall = $this->wordPressInstall($to);
        $sourceInstall = $targetInstall === null ? null : $this->wordPressInstall($from);
        if ($targetInstall === null || $sourceInstall === null) {
            return [];
        }
        $mismatch = $this->siteCopy()->tablePrefixMismatch($from, $to, $sourceInstall, $targetInstall);

        return $mismatch === null ? [] : [['field' => 'databases', 'code' => 'table_prefix_mismatch', 'message' => $mismatch]];
    }

    private function keptWordPress(ModelsUser $from, ModelsUser $to, bool $isDindDest): ?KeptSite
    {
        $targetInstall = $isDindDest ? null : $this->wordPressInstall($to);
        if ($targetInstall === null) {
            return null;
        }
        $sourceInstall = $this->wordPressInstall($from);
        if ($sourceInstall === null) {
            return null;
        }

        return $this->siteCopy()->beforePush($from, $to, $targetInstall, $sourceInstall);
    }

    /** The project's WordPress: its own, or, for a copy with no record of its own yet, the source's under its home. */
    private function wordPressInstall(ModelsUser $user): ?Install
    {
        $install = $this->ownWordPressInstall($user);
        if ($install !== null) {
            return $install;
        }
        $source = $user->liveUser;

        return $source === null ? null : $this->copiedWordPressInstall($source, $user);
    }

    /**
     * The WordPress in the directory it was installed into, else at the main domain's document root, else the only one
     * below it, which is then recorded as the project's install.
     */
    private function ownWordPressInstall(ModelsUser $user): ?Install
    {
        $domain = $user->getMainDomain();
        if ($domain === null) {
            return null;
        }
        $home = rtrim($this->system->project($user)->homeDirPath(), '/');
        $documentRoot = rtrim($home.$domain->getDocumentRoot(), '/');
        $recorded = ClassicAppType::installPathOf($user);
        $install = $this->wordPressInstalls()->find($home, $documentRoot, $recorded);
        if ($install !== null && $install->dir !== rtrim($recorded ?? $documentRoot, '/')) {
            $this->classicAppType()->recordInstall($user, $install->dir);
        }

        return $install;
    }

    /** A copy's WordPress, which has no record of its own yet: the source's install, under the copy's home and domain. */
    private function copiedWordPressInstall(ModelsUser $source, ModelsUser $copy): ?Install
    {
        $install = $this->ownWordPressInstall($source);
        if ($install === null) {
            return null;
        }
        $sourceHome = rtrim($this->system->project($source)->homeDirPath(), '/');
        $copyHome = rtrim($this->system->project($copy)->homeDirPath(), '/');
        if (! str_starts_with($install->dir, $sourceHome.'/')) {
            return null;
        }
        $relative = self::rebasedDocumentRoot(
            substr($install->dir, strlen($sourceHome)),
            (string) $source->domain,
            (string) $copy->domain,
        );

        return $this->wordPressInstalls()->at($copyHome, $copyHome.$relative);
    }

    protected function siteCopy(): SiteCopy
    {
        return new SiteCopy;
    }

    protected function wordPressInstalls(): InstallLocator
    {
        return new InstallLocator($this->system);
    }

    protected function classicAppType(): ClassicAppType
    {
        return app(ClassicAppType::class);
    }

    protected function containerSiteCopy(): ContainerSiteCopy
    {
        return new ContainerSiteCopy(fn (ModelsUser $user): WordPress => WordPress::for($user, system: $this->system, skipPlugins: true));
    }

    /**
     * A copied or pushed WordPress in the project's own containers answers as
     * its own domain. One on a database another project owns is left as it is.
     *
     * @param  list<string>  $sourceHosts  none when the source ran no WordPress
     */
    private function pointContainerWordPressAtItself(ModelsUser $copy, array $sourceHosts): void
    {
        if ($sourceHosts === [] || $this->containerSiteCopy()->pointCopyAtItself($copy, $sourceHosts)) {
            return;
        }
        Log::warning(
            "WordPress in '{$copy->username}' uses a database another project owns; its addresses were not rewritten.",
        );
    }

    /** @param  list<string>  $knownHosts  the hosts the source of $copy answered on, which its container WordPress stops naming */
    public function pointRestoredContainerSiteAtItself(ModelsUser $copy, array $knownHosts): void
    {
        RestoredContainerSite::in($this->system)->pointAtItselfFromItsOwnAddresses($copy, $knownHosts);
    }

    private function databaseCopier(): DatabaseCopier
    {
        return new DatabaseCopier($this->system->mysql());
    }

    /**
     * The source's checksums before a copy or push of its MySQL tables; null when they cannot be read, so the diff
     * compares the raw checksums for this pair.
     *
     * @param  list<array{database: string, name: string}>|null  $selection
     * @return ?list<array{database: string, name: string, checksum: string}>
     */
    private function readTableBaseline(ModelsUser $source, ?array $selection): ?array
    {
        try {
            return (new TableBaseline($this->system->mysql()->tables()))->read($source, $selection);
        } catch (\Throwable $e) {
            Log::warning("Could not read the table checksums of '{$source->username}' before its copy", ['exception' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Once the copy or push is done, what a later diff takes for alike. A failure here only costs the diff its
     * record: the copy itself is complete.
     *
     * @param  ?list<array{database: string, name: string, checksum: string}>  $sourceChecksums
     */
    private function recordTableBaseline(ModelsUser $source, ModelsUser $target, ?array $sourceChecksums, bool $replace): void
    {
        if ($sourceChecksums === null) {
            return;
        }

        try {
            (new TableBaseline($this->system->mysql()->tables()))->record($source, $target, $sourceChecksums, $replace);
        } catch (\Throwable $e) {
            Log::warning("Could not record the table checksums of '{$source->username}' and '{$target->username}'", ['exception' => $e->getMessage()]);
        }
    }

    private function pgsqlCopier(): ProjectDatabaseCopier
    {
        return new ProjectDatabaseCopier($this->system->pgsql());
    }

    private function copiedDatabaseLogins(): CopiedDatabaseLogins
    {
        return new CopiedDatabaseLogins($this->system->mysql(), $this->system->pgsql());
    }

    private function appDatabaseCopy(): AppDatabaseCopy
    {
        return new AppDatabaseCopy($this->system->mysql());
    }

    /**
     * A container target's application database, replaced with the source's
     * under the same rollback dump a classic push takes.
     *
     * @param  array<string, string>  $rollbacks  destination database => rollback dump
     */
    private function pushAppDatabase(
        ModelsUser $from,
        ModelsUser $to,
        string $rollbackDir,
        array &$rollbacks,
        ?ProvisionedAppDatabase &$provisioned,
    ): DatabaseCopyResult {
        if (! AppDatabase::isOwnedBy($from)) {
            return new DatabaseCopyResult;
        }
        $this->prepareRollbackDir($rollbackDir);

        return $this->appDatabaseCopy()->intoTarget($from, $to, $rollbackDir, $rollbacks, $provisioned);
    }

    /**
     * The pushed run file carries the source's database and address; the target
     * keeps its own, as a classic target keeps its wp-config.php.
     */
    private function keepTargetRunFileValues(
        ModelsUser $from,
        ModelsUser $to,
        Project $toProject,
        string $incomingDir,
        ?ProvisionedAppDatabase &$provisioned,
    ): void {
        if (AppDatabase::isOwnedBy($from)) {
            $this->appDatabaseCopy()->ensureTargetHasOne($to, $provisioned);
        }
        $toProject->repointCopiedRunFile($from, self::incomingRunFile($incomingDir));
    }

    private static function incomingRunFile(string $incomingDir): string
    {
        return rtrim($incomingDir, '/').'/project/'.EngineArtifacts::RUN_COMPOSE;
    }

    /**
     * The swap moves every top-level entry of .incoming into the root-owned home, where
     * root later chmods and writes fixed names such as .panelalpha and project.
     */
    private function refuseIncomingLinks(string $incomingDir): void
    {
        $process = $this->system->runProcess(
            Privileged::files()->symlinksIn($incomingDir),
            [],
            self::PROCESS_TIMEOUT_SECONDS,
        );
        if (! $process->isSuccessful()) {
            throw new \RuntimeException('Failed to check .incoming for symbolic links before the push swap');
        }

        $links = array_values(array_filter(array_map('trim', preg_split('/\R/', $process->getOutput()) ?: [])));
        if ($links !== []) {
            throw new \RuntimeException(sprintf(
                'Refusing to push: the copied home holds a symbolic link at its top level (%s).',
                implode(', ', array_map('basename', $links)),
            ));
        }
    }

    private function pathIsSymlinkAsRoot(string $path): bool
    {
        return $this->system->runProcess(Privileged::files()->isSymlink($path))->isSuccessful();
    }

    private function cleanupPath(string $path): void
    {
        if (! $this->pathExistsAsRoot($path) && ! $this->pathIsSymlinkAsRoot($path)) {
            return;
        }

        $this->runPushProcess(Privileged::files()->removeTree($path), "Failed to remove '{$path}'");
    }

    /** Core's own: the queue worker writes the dumps and reads them back, with no root step in between. */
    public function prepareRollbackDir(string $directory): void
    {
        if (is_link($directory)) {
            throw new \RuntimeException("Refusing to use '{$directory}': it is a symlink.");
        }
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException("Failed to prepare the push database rollback directory '{$directory}'");
        }
        chmod($directory, 0700);
    }

    private function removeRollbackDir(string $directory): void
    {
        if (is_dir($directory) && ! is_link($directory) && ! File::deleteDirectory($directory)) {
            throw new \RuntimeException("Failed to remove '{$directory}'");
        }
    }

    private function cloneOrCopy(
        ModelsUser $source,
        ModelsUser $dest,
        bool $asStaging,
        bool $copyDatabases = true,
        ?callable $log = null,
    ): ?DatabaseCopyResult {
        $copy = $this->newCopyAttempt($source, $dest, $asStaging, $copyDatabases);
        $step = $log ?? static function (string $line): void {};

        try {
            $this->assertCanCopy($copy);
            $step("Creating {$dest->username}");
            $this->createCopyDestination($copy);
            $this->prepareCopyWhileRunning($copy);
            $step("Pausing {$source->username} and copying its files".($copy->isDindDest ? ' and volumes' : ''));
            $this->copyWhileSourcePaused($copy);
            $this->adoptAppPort($copy);
            $domainModel = $this->copyDomain($copy);
            $this->copyClassicSite($copy, $domainModel, $log);
            $this->copyPgsqlDatabases($copy, $log);
            $step("Starting {$dest->username}");
            $this->serveCopy($copy, $domainModel);
            $this->startCopiedApp($copy);
            $this->markCopySucceeded($copy);

            return self::withVolumeWarnings($copy->databaseResult, [...$copy->volumeWarnings, ...self::namesNotCopied($source), ...self::cronJobsDisabled($copy->disabledCronJobs)]);
        } catch (\Throwable $e) {
            $this->resumeSourceAfterFailedCopy($copy);
            $this->retainDestinationAfterFailure($dest, $e, $asStaging);
            throw $e;
        }
    }

    private function newCopyAttempt(ModelsUser $source, ModelsUser $dest, bool $asStaging, bool $copyDatabases): CopyAttempt
    {
        return new CopyAttempt(
            $source,
            $dest,
            $this->system->project($source),
            $this->system->project($dest),
            self::isDind($dest),
            $asStaging,
            $copyDatabases,
        );
    }

    private function assertCanCopy(CopyAttempt $copy): void
    {
        self::assertSameTemplate($copy->source, $copy->dest);
        self::assertNotPending($copy->source);
        if (! $copy->asStaging) {
            self::assertNotPending($copy->dest);
        } else {
            self::assertCanCopyIntoStaging($copy->source, $copy->dest);
        }
        $this->assertWordPressCanBeCopied($copy->source, $copy->copyDatabases);
    }

    /** The destination account, its Linux user and its running containers, deployed as the source is. */
    private function createCopyDestination(CopyAttempt $copy): void
    {
        $copy->dest->applyDeploySnapshotFrom($copy->source);
        $copy->dest->save();

        $copy->destProject->createDirectories();
        $osUser = $copy->destProject->createLinuxUser();
        $copy->dest->setDetails([
            'UID' => $osUser['UID'],
            'GID' => $osUser['GID'],
        ]);
        $copy->dest->save();
        // Before the first file the account writes: a reused uid may still carry an earlier holder's quota.
        $copy->destProject->configureQuota();
        $copy->destProject->copyCustomIniFrom($copy->sourceProject);
        MaintenanceMode::writePageOfCopy($copy->dest, $this->system);
        $copy->destProject->createFromTemplate();
        $copy->disabledCronJobs = $copy->destProject->copyCronDisabledFrom($copy->sourceProject);
        $copy->destProject->start();
        $copy->destProject->fixPermissions();
        $copy->destProject->waitForAllRunning();
    }

    /** What is read or copied before the source is paused. */
    private function prepareCopyWhileRunning(CopyAttempt $copy): void
    {
        $copy->containerHosts = self::isDind($copy->dest) && self::copiesContainerSiteData($copy)
            ? $this->containerSiteCopy()->sourceHosts($copy->source)
            : [];
        if ($copy->isDindDest) {
            $this->provideCopyImagesWhileRunning($copy);
        }
    }

    private function copyWhileSourcePaused(CopyAttempt $copy): void
    {
        $copy->sourcePaused = $copy->sourceProject->copyVolumesForClone()?->pauseSourceForCopy() ?? false;

        try {
            $this->copyHomeAndApp($copy);
            $this->copyVolumeData($copy);
        } finally {
            if ($copy->sourcePaused) {
                $this->resumeSourceAfterCopy($copy->sourceProject);
                $copy->sourcePaused = false;
            }
        }
    }

    private function copyHomeAndApp(CopyAttempt $copy): void
    {
        $copy->destProject->copyHomeDirFrom($copy->sourceProject);
        $copy->destProject->copyProjectConfigFrom($copy->sourceProject);
        if ($copy->isDindDest) {
            $copy->databaseResult = $this->appDatabaseCopy()->intoCopy($copy->source, $copy->dest, $copy->copyDatabases);
            if ($copy->copyDatabases) {
                $copy->databaseResult = $this->appDatabaseCopy()->otherDatabasesIntoCopy($copy->source, $copy->dest, $copy->databaseResult);
            }
            $copy->destProject->repointCopiedRunFile($copy->source);
            if (self::copiesInstalledData($copy)) {
                $copy->destProject->finishCopiedInstall();
            }
            $copy->destProject->adoptCopiedEnvVars($copy->source);
            $copy->destProject->repointCopiedAppFiles($copy->source);
            $logins = self::copiedLogins($copy);
            if ($logins !== null) {
                $copy->databaseResult = $this->copiedDatabaseLogins()->pointCopyAtItsOwn($copy->destProject, $copy->source, $logins);
            }
            $copy->destProject->buildCopiedImages();
        }
    }

    /** An application database left empty still needs the install; data in the volumes always goes with the copy. */
    private static function copiesInstalledData(CopyAttempt $copy): bool
    {
        return ! $copy->sourceProject->hasUnfinishedInstall() && ($copy->copyDatabases || ! AppDatabase::isOwnedBy($copy->source));
    }

    /**
     * The MySQL databases copied so far and the PostgreSQL ones {@see copyPgsqlDatabases()} copies after them, under
     * the names it gives them: the files are pointed at both before the copy's images are built.
     */
    private static function copiedLogins(CopyAttempt $copy): ?DatabaseCopyResult
    {
        $pgsql = $copy->copyDatabases ? ProjectDatabaseCopier::namesInCopy($copy->source, $copy->dest) : new DatabaseCopyResult;
        if (! $pgsql->hasPgsqlNames()) {
            return $copy->databaseResult;
        }

        return ($copy->databaseResult ?? new DatabaseCopyResult)->merge($pgsql);
    }

    /**
     * A container WordPress keeps its database in the volumes, which always go, or in the application database, which
     * goes only with the databases: one left empty has no addresses to rewrite.
     */
    private static function copiesContainerSiteData(CopyAttempt $copy): bool
    {
        return $copy->copyDatabases || ! AppDatabase::isOwnedBy($copy->source);
    }

    private function copyVolumeData(CopyAttempt $copy): void
    {
        $this->prepareVolumes($copy->destProject);
        $srcCount = $this->countVolumeDataDirs($copy->sourceProject);
        $copied = $copy->destProject->copyVolumeDataFrom($copy->sourceProject);
        if ($srcCount > 0 && $copied !== $srcCount) {
            throw new \RuntimeException(
                "Failed to copy DinD volume data from source ({$copied} of {$srcCount} volumes copied)."
            );
        }
        $copy->volumeWarnings = $copy->sourceProject->anonymousVolumeWarnings();
    }

    /** The port the copied app listens on, or the source's when the copy names none. */
    private function adoptAppPort(CopyAttempt $copy): void
    {
        $this->adoptAppPortFrom($copy->source, $copy->dest, $copy->destProject);
    }

    private function adoptAppPortFrom(ModelsUser $source, ModelsUser $dest, Project $destProject): void
    {
        $detectedPort = $this->detectAppPort($destProject);
        $srcDetails = $source->getDetails();
        if ($detectedPort !== null) {
            $dest->setAppPort($detectedPort);
            $dest->save();
        } elseif (array_key_exists('app_port', $srcDetails)) {
            $dest->setAppPort(
                $srcDetails['app_port'] !== null ? (int) $srcDetails['app_port'] : null
            );
            $dest->save();
        }
    }

    private function copyDomain(CopyAttempt $copy): DomainModel
    {
        $domainModel = $copy->dest->domains()->where('domain', $copy->dest->domain)->first();
        if ($domainModel === null) {
            throw new \RuntimeException('Destination has no domain row.');
        }

        return $domainModel;
    }

    /** A classic copy's document root under its own domain, and its databases. */
    private function copyClassicSite(CopyAttempt $copy, DomainModel $domainModel, ?callable $log): void
    {
        if ($copy->isDindDest) {
            return;
        }

        $this->rebaseDocumentRoot($copy->destProject, $copy->source, $copy->dest, $domainModel);
        if ($copy->copyDatabases) {
            if ($copy->asStaging) {
                $copy->sourceChecksums = $this->readTableBaseline($copy->source, null);
            }
            $copy->databaseResult = $this->databaseCopier()->copyProjectDatabases(
                $copy->source,
                $copy->dest,
                $log ?? static function (string $line): void {}
            );
        }
    }

    /** PostgreSQL databases and users are copied under the new prefix whatever the template. */
    private function copyPgsqlDatabases(CopyAttempt $copy, ?callable $log): void
    {
        if ($copy->copyDatabases) {
            $this->pgsqlCopier()->copyProjectDatabases($copy->source, $copy->dest, $log ?? static function (string $line): void {});
        }
    }

    /** A container copy with no app to start serves its document root, as its source does until something is deployed. */
    private function serveCopy(CopyAttempt $copy, DomainModel $domainModel): void
    {
        if ($copy->isDindDest && ! $copy->destProject->hasUserApp()) {
            $this->rebaseDocumentRoot($copy->destProject, $copy->source, $copy->dest, $domainModel);
        } else {
            $copy->destProject->syncGeneratedProxyRules();
        }
        $this->system->project($copy->dest)->domain($domainModel)->create();
        if (! $copy->isDindDest) {
            $this->pointCopiedWordPressAtItself($copy->source, $copy->dest, $copy->databaseResult);
        }
    }

    /**
     * A copy of a WordPress whose own wp-config.php cannot be found is refused: it
     * would keep writing to the source's database. The copy records its own install.
     */
    private function pointCopiedWordPressAtItself(ModelsUser $source, ModelsUser $copy, ?DatabaseCopyResult $databases): void
    {
        $install = $this->copiedWordPressInstall($source, $copy);
        if ($install === null) {
            if ($this->wordPressInstall($source) === null) {
                return;
            }
            throw new \RuntimeException(
                "The copy of '{$source->username}' holds no wp-config.php of its WordPress, so it would keep using "
                ."the source's database; the copy is not finished."
            );
        }
        $this->siteCopy()->pointCopyAtItself($copy, $databases, $install);
        $this->classicAppType()->recordInstall($copy, $install->dir);
    }

    /**
     * A PHP hosting backup of $source restored into $copy, a project of its own: the main domain's directory and document
     * root move under the copy's domain, as a clone's do, and a WordPress among the restored files is pointed at the
     * databases restored for it and answers as the copy's domain. WordPress is looked for in the copy's own files, where
     * the source recorded it or below the document root, so one the source moved or removed since the backup is not
     * missed and left signing in to the source's database.
     *
     * @throws UnclearInstall when the copy holds several WordPress installs
     */
    public function serveRestoredSite(ModelsUser $source, ModelsUser $copy, DatabaseCopyResult $databases): void
    {
        $this->serveSiteCopiedFrom(new CopiedSite(
            (string) $source->domain,
            self::sourceDocumentRoot($source),
            rtrim($this->system->project($source)->homeDirPath(), '/'),
            ClassicAppType::installPathOf($source),
        ), $copy, $databases);
    }

    /**
     * The site restored under the source's domain name, left behind when it could not take the copy's: nothing serves it,
     * and it would count against the copy's disk as content of its own. Best effort: the move's error is the one reported.
     */
    private function removeUnservedSiteCopy(Project $copyProject, string $sourceDomain, ModelsUser $copy): void
    {
        if ($sourceDomain === ''
            || strtolower($sourceDomain) === strtolower((string) $copy->domain)
            || $copy->domains()->where('domain', strtolower($sourceDomain))->exists()
        ) {
            return;
        }
        $stray = rtrim($copyProject->homeDirPath(), '/').'/'.$sourceDomain;
        try {
            if (! $this->pathIsSymlinkAsRoot($stray) && $this->pathIsDirectoryAsRoot($stray)) {
                $this->runPushProcess(Privileged::files()->removeTree($stray), "Failed to remove '{$stray}'");
            }
        } catch (\Throwable $cleanup) {
            Log::warning('A restored site that could not be served was not removed', [
                'project' => $copy->username,
                'path' => $stray,
                'exception' => $cleanup->getMessage(),
            ]);
        }
    }

    /** {@see serveRestoredSite()} for a source known by where it served its site. */
    public function serveSiteCopiedFrom(CopiedSite $source, ModelsUser $copy, DatabaseCopyResult $databases): void
    {
        $domain = $copy->getMainDomain() ?? throw new \RuntimeException("Project '{$copy->username}' has no main domain.");
        $copyProject = $this->system->project($copy);
        try {
            $this->rebaseDocumentRootFrom($copyProject, $source->documentRoot, $source->domain, $copy, $domain);
        } catch (\Throwable $e) {
            $this->removeUnservedSiteCopy($copyProject, $source->domain, $copy);
            throw $e;
        }

        $home = rtrim($copyProject->homeDirPath(), '/');
        $install = $this->wordPressInstalls()->find(
            $home,
            $home.$domain->getDocumentRoot(),
            self::restoredInstallPath($source, $copy, $home),
        );
        if ($install === null) {
            return;
        }
        $this->removeSourceCacheDropIns($source, $copy, $install);
        $this->siteCopy()->pointCopyAtItself($copy, $databases, $install);
        $this->classicAppType()->recordInstall($copy, $install->dir);
    }

    /** Where the source recorded its WordPress, under the copy's home and domain; null when it recorded none there. */
    private static function restoredInstallPath(CopiedSite $source, ModelsUser $copy, string $copyHome): ?string
    {
        $recorded = $source->installPath;
        if ($recorded === null || ! str_starts_with($recorded, $source->home.'/')) {
            return null;
        }

        return $copyHome.self::rebasedDocumentRoot(substr($recorded, strlen($source->home)), $source->domain, (string) $copy->domain);
    }

    /**
     * A cache drop-in that names the source's home reaches files the copy's container cannot see, and WP-CLI loads
     * object-cache.php even with plugins skipped, so it goes before WordPress is booted. WordPress runs without either,
     * and the cache plugin writes its own again. One that names no other home reaches only the copy's own cache, as
     * every project runs its own Redis, and stays.
     */
    private function removeSourceCacheDropIns(CopiedSite $source, ModelsUser $copy, Install $install): void
    {
        $sourceHome = $source->home.'/';
        $filesystem = $this->system->filesystem();
        foreach (self::CACHE_DROP_INS as $dropIn) {
            $path = $install->dir.'/wp-content/'.$dropIn;
            if (! $filesystem->fileExists($path) || $filesystem->isSymlink($path)) {
                continue;
            }
            if (str_contains($filesystem->fileGetContents($path), $sourceHome)) {
                $this->system->project($copy)->fileManager()->remove($path);
            }
        }
    }

    /** The clone of a suspended project is suspended too, and runs no containers. */
    private function startCopiedApp(CopyAttempt $copy): void
    {
        if (! $copy->dest->isSuspended() && ($copy->dest->hasGitProject() || $copy->dest->getTemplate() === 'dind') && $copy->destProject->hasUserApp()) {
            $result = $copy->destProject->startUserApp();
            if (($result['exit_code'] ?? 1) !== 0) {
                $output = trim(($result['stderr'] ?? '').' '.($result['stdout'] ?? ''));
                throw new \RuntimeException(
                    $output !== '' ? $output : 'Failed to start application.'
                );
            }
        }
        $this->pointContainerWordPressAtItself($copy->dest, $copy->containerHosts);
    }

    private function markCopySucceeded(CopyAttempt $copy): void
    {
        $this->recordTableBaseline($copy->source, $copy->dest, $copy->sourceChecksums, replace: true);
        $copy->dest->markDeploySucceeded();
        $copy->dest->setDetails(['error' => null]);
        if ($copy->asStaging) {
            self::leavePending($copy->dest);
            $copy->dest->mergeAsyncStatus(['staging' => 'completed']);
        }
        $copy->dest->save();
    }

    /** A status saved by someone else meanwhile, such as a suspension, is theirs and stays. */
    private static function leavePending(ModelsUser $dest): void
    {
        $status = ModelsUser::query()->whereKey($dest->getKey())->value('status') ?? $dest->status;
        $dest->status = $status === 'pending' ? 'active' : $status;
    }

    /** Best effort: the error the copy failed with is the one reported. */
    private function resumeSourceAfterFailedCopy(CopyAttempt $copy): void
    {
        if (! $copy->sourcePaused) {
            return;
        }

        try {
            $this->resumeSourceAfterCopy($copy->sourceProject);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * A classic WordPress copy is pointed at the databases copied for it, so one without them, or of a source whose
     * WordPress cannot be told apart, is refused before anything is copied.
     *
     * @return list<array{field: string, code: string, message: string}>
     */
    public function wordPressCopyProblems(ModelsUser $source, bool $copyDatabases): array
    {
        if (self::isDind($source)) {
            return [];
        }
        try {
            $install = $this->wordPressInstall($source);
        } catch (UnclearInstall $e) {
            return [['field' => 'project', 'code' => 'wordpress_install_unclear', 'message' => $e->getMessage()]];
        }
        if ($copyDatabases || $install === null) {
            return [];
        }

        return [[
            'field' => 'copy_databases',
            'code' => 'wordpress_copy_needs_databases',
            'message' => "Project '{$source->username}' runs WordPress, and a copy of it needs its own databases "
                ."or it would use the source's; leave copy_databases true.",
        ]];
    }

    private function assertWordPressCanBeCopied(ModelsUser $source, bool $copyDatabases): void
    {
        $problems = $this->wordPressCopyProblems($source, $copyDatabases);
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    /**
     * A first copy of the source's home and the images its run file names reach the copy while the source runs, as a
     * Railpack build or base image transfer takes minutes; the copy once it is stopped moves only what changed. The
     * first copy's run file is pointed at the copy too, as the source's home is no place for the copy to build from.
     */
    private function provideCopyImagesWhileRunning(CopyAttempt $copy): void
    {
        $destProject = $copy->destProject;
        $destProject->copyHomeDirFrom($copy->sourceProject, sourceRunning: true);
        $destProject->repointCopiedRunFile($copy->source);
        $destProject->provideCopiedImages();
        $destProject->buildCopiedImages();
    }

    /**
     * @param  list<string>  $warnings
     */
    private static function withVolumeWarnings(?DatabaseCopyResult $result, array $warnings): ?DatabaseCopyResult
    {
        return $warnings === [] ? $result : ($result ?? new DatabaseCopyResult)->withWarnings($warnings);
    }

    /**
     * The source's cron jobs, which a copy gets disabled so it does not run them beside its source.
     *
     * @param  list<string>  $jobs
     * @return list<string>
     */
    private static function cronJobsDisabled(array $jobs): array
    {
        return $jobs === [] ? [] : ['The source\'s cron jobs were copied disabled, so the copy does not run them beside its '
            .'source: '.implode('; ', $jobs).'. Add a job to the copy again to run it there.'];
    }

    /**
     * The source's addon domains, subdomains and main-domain aliases, which a copy does not get since a name belongs to
     * one project, as a warning: the copy said nothing about them, though their files were copied.
     *
     * @return list<string>
     */
    private static function namesNotCopied(ModelsUser $source): array
    {
        $domains = [];
        $aliases = [];
        foreach ($source->domains()->getQuery()->orderBy('id')->get() as $domain) {
            /** @var DomainModel $domain */
            if ($domain->type !== 'main') {
                $domains[] = $domain->domain;

                continue;
            }
            foreach ($domain->getAliases() as $alias) {
                if ($alias !== 'www.'.$domain->domain) {
                    $aliases[] = $alias;
                }
            }
        }
        $names = array_filter([
            $domains === [] ? null : 'domains '.implode(', ', $domains),
            $aliases === [] ? null : 'aliases '.implode(', ', $aliases),
        ]);

        return $names === [] ? [] : ['The source\'s '.implode(' and ', $names).' were not copied: a name belongs to one '
            .'project. Add names of its own to the copy if it needs them.'];
    }

    private function retainDestinationAfterFailure(ModelsUser $dest, \Throwable $e, bool $asStaging): void
    {
        try {
            $dest->setDetails([
                'error' => $e->getMessage(),
                'deployment_status' => 'failed',
            ]);
            if ($asStaging) {
                $dest->mergeAsyncStatus(['staging' => 'failed']);
            }
            $dest->save();
        } catch (\Throwable $ignored) {
        }
    }

    public static function templateKey(ModelsUser $user): string
    {
        return $user->getTemplate() ?? '';
    }

    public static function assertSameTemplate(ModelsUser $a, ModelsUser $b): void
    {
        if (self::templateKey($a) === self::templateKey($b)) {
            return;
        }
        $left = $a->getTemplate() ?? 'null';
        $right = $b->getTemplate() ?? 'null';
        throw new \RuntimeException(
            "Projects '{$a->username}' ({$left}) and '{$b->username}' ({$right}) have different templates.",
            422
        );
    }

    public static function assertNotPending(ModelsUser $user): void
    {
        if ($user->status === 'pending') {
            throw new \RuntimeException("Project '{$user->username}' is pending.", 422);
        }
    }

    public static function assertIdle(ModelsUser $user): void
    {
        $async = $user->asyncStatus();
        if (($async['staging'] ?? null) === 'running') {
            throw ProjectBusyException::stagingRunning($user->username);
        }
        if (self::isPushing($user)) {
            throw ProjectBusyException::pushRunning($user->username);
        }
        app(ProjectRebuild::class)->assertIdle($user);
    }

    /**
     * A staging copy, push, fill or project copy runs as its destination's task, so the project it reads from is found
     * by the source (staging pair) or `from` (fill, copy) its task names.
     *
     * @throws ProjectBusyException
     */
    public static function assertNotBeingCopied(ModelsUser $user): void
    {
        $copy = Task::query()
            ->where(static fn ($query) => $query
                ->where(static fn ($pair) => $pair
                    ->whereIn('job_type', [CreateStaging::class, PushState::class])
                    ->where('details->source', $user->username))
                ->orWhere(static fn ($fill) => $fill
                    ->whereIn('job_type', [FillProject::class, CopyProject::class])
                    ->where('details->from', $user->username)))
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->orderByDesc('id')
            ->first();
        if ($copy !== null) {
            throw ProjectBusyException::taskRunning($user->username, $copy);
        }
    }

    /**
     * 409 while a push into this project or the other of its staging pair is
     * queued or running: the flag is on the target, and the push reads its source.
     *
     * @throws ProjectBusyException
     */
    public static function assertNoPushInPair(ModelsUser $user): void
    {
        foreach ([$user, $user->liveUser, $user->stagingUser] as $side) {
            if ($side !== null && self::isPushing($side)) {
                throw ProjectBusyException::pushRunning($user->username);
            }
        }
    }

    /** The push flag a push sets on its target when it is accepted. */
    private static function isPushing(ModelsUser $user): bool
    {
        return ($user->asyncStatus()['push'] ?? null) === 'running';
    }

    /**
     * Both projects of a push idle, and neither with a database rename queued or running.
     *
     * @throws ProjectBusyException
     */
    public static function assertPushIdle(ModelsUser $from, ModelsUser $to): void
    {
        self::assertIdle($from);
        self::assertIdle($to);
        self::assertNoDatabaseRename($from, $to);
    }

    /**
     * 409 while a database rename of one of the projects is queued or running:
     * a push would copy or replace a database whose tables are being moved.
     *
     * @throws ProjectBusyException
     */
    private static function assertNoDatabaseRename(ModelsUser ...$users): void
    {
        $rename = Task::query()
            ->whereIn('username', array_map(static fn (ModelsUser $user): string => $user->username, $users))
            ->whereIn('job_type', [RenameMysqlDatabase::class, RenamePgsqlDatabase::class])
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->orderBy('id')
            ->first();
        if ($rename !== null) {
            throw ProjectBusyException::taskRunning((string) $rename->username, $rename);
        }
    }

    public static function assertCanCreate(ModelsUser $source, ?string $destPrefix = null): void
    {
        $problems = self::createProblems($source, $destPrefix);
        if ($problems !== []) {
            throw new \RuntimeException($problems[0]['message'], 422);
        }
    }

    /**
     * Validates a live→pending-staging copy job. Does not check whether the live
     * project already has a staging row (the dest row exists by design).
     */
    public static function assertCanCopyIntoStaging(ModelsUser $source, ModelsUser $dest): void
    {
        self::assertSameTemplate($source, $dest);
        self::assertNotPending($source);
        if ($source->isSuspended()) {
            throw new \RuntimeException(self::suspendedStagingSource($source), 422);
        }
        if ($source->isStaging()) {
            throw new \RuntimeException(
                "Project '{$source->username}' is a staging project and cannot create staging.",
                422
            );
        }
        if ((int) $dest->staging !== (int) $source->id) {
            throw new \RuntimeException(
                "Projects '{$source->username}' and '{$dest->username}' are not a staging pair.",
                422
            );
        }
        if ($dest->status !== 'pending') {
            throw new \RuntimeException("Project '{$dest->username}' is not pending.", 422);
        }
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function createProblems(ModelsUser $source, ?string $destPrefix = null): array
    {
        $problems = self::stagingSourceProblems($source);

        if ($destPrefix !== null) {
            $problems = [...$problems, ...self::databaseNameProblems($source, $destPrefix, 'new_username')];
        }

        return $problems;
    }

    /** A suspension is the operator's (abuse, an unpaid service): a staging copy, made active, would serve the site. */
    public static function suspendedStagingSource(ModelsUser $source): string
    {
        return "Project '{$source->username}' is suspended, and a staging copy would serve its site; unsuspend it first.";
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function stagingSourceProblems(ModelsUser $source): array
    {
        $problems = [];
        if ($source->status === 'pending') {
            $problems[] = [
                'field' => 'project',
                'code' => 'project_pending',
                'message' => "Project '{$source->username}' is pending.",
            ];
        }
        if ($source->isSuspended()) {
            $problems[] = [
                'field' => 'project',
                'code' => EnsureProjectNotSuspended::CODE,
                'message' => self::suspendedStagingSource($source),
            ];
        }
        if ($source->isStaging()) {
            $problems[] = [
                'field' => 'project',
                'code' => 'project_is_staging',
                'message' => "Project '{$source->username}' is a staging project and cannot create staging.",
            ];
        }
        if ($source->exists && $source->stagingUser()->exists()) {
            $problems[] = [
                'field' => 'project',
                'code' => 'project_has_staging',
                'message' => 'Project already has a staging.',
            ];
        }

        return $problems;
    }

    /**
     * Refuse a copy whose database or user names would not fit the destination
     * prefix, before any account or database is created.
     */
    public static function assertDatabaseNamesFit(ModelsUser $source, string $destPrefix, string $field = 'new_username'): void
    {
        self::refuseNameProblems(self::databaseNameProblems($source, $destPrefix, $field));
    }

    /**
     * {@see assertDatabaseNamesFit()} for a source named by its prefix, its databases and its MySQL users.
     *
     * @param  list<string>  $databases
     * @param  list<string>  $users
     */
    public static function assertCopiedNamesFit(string $sourcePrefix, array $databases, array $users, string $destPrefix, string $field = 'new_username'): void
    {
        self::refuseNameProblems(self::copiedNameProblems($sourcePrefix, $databases, $users, $destPrefix, $field));
    }

    /**
     * @param  list<array{field: string, code: string, message: string}>  $problems
     */
    private static function refuseNameProblems(array $problems): void
    {
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function databaseNameProblems(ModelsUser $source, string $destPrefix, string $field): array
    {
        if (! $source->exists) {
            return [];
        }

        return [
            ...self::copiedNameProblems(
                $source->getMysqlPrefix(),
                $source->mysqlDatabases->pluck('database')->map(strval(...))->all(),
                $source->mysqlUsers->pluck('user')->map(strval(...))->all(),
                $destPrefix,
                $field,
            ),
            ...ProjectDatabaseCopier::nameProblems($source, $destPrefix, $field),
        ];
    }

    /**
     * @param  list<string>  $databases
     * @param  list<string>  $users
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function copiedNameProblems(string $sourcePrefix, array $databases, array $users, string $destPrefix, string $field): array
    {
        return [
            ...self::mappedDatabaseNameProblems($databases, $sourcePrefix, $destPrefix, $field),
            ...self::mappedUserNameProblems($users, $sourcePrefix, $destPrefix, $field),
        ];
    }

    /**
     * @param  list<string>  $users
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function mappedUserNameProblems(array $users, string $sourcePrefix, string $destPrefix, string $field): array
    {
        $problems = [];

        foreach ($users as $name) {
            $mapped = DatabaseCopier::mapName($name, $sourcePrefix, $destPrefix);
            if (strlen($mapped) > 32) {
                $problems[] = [
                    'field' => $field,
                    'code' => 'database_user_name_too_long',
                    'message' => "MySQL user '{$name}' maps to '{$mapped}', longer than 32 characters.",
                ];
            }
        }

        return $problems;
    }

    /**
     * @param  list<string>  $databases
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function mappedDatabaseNameProblems(array $databases, string $sourcePrefix, string $destPrefix, string $field): array
    {
        $problems = [];

        foreach ($databases as $name) {
            $mapped = DatabaseCopier::mapName($name, $sourcePrefix, $destPrefix);
            if (! Mysql::isValidDatabaseName($name)) {
                $problems[] = [
                    'field' => $field,
                    'code' => 'database_name_unsupported',
                    'message' => "Database '{$name}' is outside the name grammar the engine can copy.",
                ];
            } elseif (strlen($mapped) > 64) {
                $problems[] = [
                    'field' => $field,
                    'code' => 'database_name_too_long',
                    'message' => "Database '{$name}' maps to '{$mapped}', longer than 64 characters.",
                ];
            }
        }

        return $problems;
    }

    public static function assertCanPush(ModelsUser $from, ModelsUser $to): void
    {
        $problems = self::pushProblems($from, $to);
        if ($problems !== []) {
            throw new \RuntimeException($problems[0]['message'], 422);
        }
    }

    private static function assertPushCarriesSomething(ModelsUser $from, ModelsUser $to, bool $files, bool $databases): void
    {
        $problems = self::emptyPushProblems($from, $to, $files, $databases);
        if ($problems !== []) {
            throw new \RuntimeException($problems[0]['message'], 422);
        }
    }

    /**
     * An empty selection is not a whole-database push: it would drop every table the target holds alone.
     *
     * @param  list<array{database: string, name: string}>|null  $tables
     */
    private static function assertTablesSelectSomething(?array $tables): void
    {
        if ($tables === []) {
            throw new \RuntimeException('Selecting tables needs at least one table.', 422);
        }
    }

    /**
     * Without its files a push carries only databases: a container project's application database the engine made for
     * it, a PHP hosting project's MySQL databases, and either one's PostgreSQL databases. A source without them would stop
     * and restart both apps to carry nothing.
     *
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function emptyPushProblems(ModelsUser $from, ModelsUser $to, bool $files, bool $databases): array
    {
        if ($files || ! $databases || $from->pgsqlDatabases()->exists()) {
            return [];
        }
        if (self::isDind($to)) {
            return AppDatabase::isOwnedBy($from) ? [] : [self::nothingToPush(
                "Nothing to push: files are disabled, and '{$from->username}' has neither an application database "
                    .'nor a PostgreSQL database, the only databases a container project pushes without its files.'
            )];
        }

        return $from->mysqlDatabases()->exists() ? [] : [self::nothingToPush(
            "Nothing to push: files are disabled, and '{$from->username}' has no MySQL or PostgreSQL databases."
        )];
    }

    /** @return array{field: string, code: string, message: string} */
    private static function nothingToPush(string $message): array
    {
        return ['field' => 'databases', 'code' => 'nothing_to_push', 'message' => $message];
    }

    /**
     * A target database the push would load as an account sites-db cannot give a sign-in of its own for the import.
     *
     * @param  array<int, mixed>|null  $tables
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function importAccountProblems(ModelsUser $from, ModelsUser $to, bool $databases, ?array $tables, Mysql $mysql): array
    {
        if (! $databases) {
            return [];
        }

        $problems = [];
        foreach (self::pushedTargetDatabases($from, $to, $tables) as $database) {
            $account = $mysql->importAccount($to, $database);
            if ($account->user !== '' && ! $mysql->users()->signsInNatively($account->user)) {
                $problems[] = [
                    'field' => 'databases',
                    'code' => 'import_account_unsupported',
                    'message' => "'{$database}' is loaded as its account '{$account->user}', which does not exist or does "
                        .'not sign in with mysql_native_password, so it cannot be pushed into.',
                ];
            }
        }

        return $problems;
    }

    /**
     * The target's existing databases a push would load into.
     *
     * @param  array<int, mixed>|null  $tables
     * @return list<string>
     */
    private static function pushedTargetDatabases(ModelsUser $from, ModelsUser $to, ?array $tables): array
    {
        if (self::isDind($to)) {
            return AppDatabase::isOwnedBy($from) && AppDatabase::isOwnedBy($to) ? [AppDatabase::nameFor($to)] : [];
        }

        $owned = $to->mysqlDatabases()->pluck('database')->all();
        if ($tables === null) {
            return array_values(array_unique(array_intersect(self::pushedDatabaseNames($from, $to), $owned)));
        }

        $sources = array_map(static fn (mixed $selection): mixed => is_array($selection) ? ($selection['database'] ?? null) : null, $tables);
        $targets = [];
        foreach ($sources as $source) {
            $target = is_string($source) ? DatabaseCopier::mapName($source, $from->getMysqlPrefix(), $to->getMysqlPrefix()) : null;
            if ($target !== null && in_array($target, $owned, true)) {
                $targets[$target] = $target;
            }
        }

        return array_values($targets);
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function pushProblems(ModelsUser $from, ModelsUser $to): array
    {
        $problems = [];
        if (self::templateKey($from) !== self::templateKey($to)) {
            $left = $from->getTemplate() ?? 'null';
            $right = $to->getTemplate() ?? 'null';
            $problems[] = [
                'field' => 'target',
                'code' => 'target_template_mismatch',
                'message' => "Projects '{$from->username}' ({$left}) and '{$to->username}' ({$right}) have different templates.",
            ];
        }
        if ($from->status === 'pending') {
            $problems[] = [
                'field' => 'project',
                'code' => 'project_pending',
                'message' => "Project '{$from->username}' is pending.",
            ];
        }
        if ($to->status === 'pending') {
            $problems[] = [
                'field' => 'target',
                'code' => 'target_pending',
                'message' => "Project '{$to->username}' is pending.",
            ];
        }
        $problems = [...$problems, ...self::stagingPairProblems($from, $to)];

        return [...$problems, ...self::databaseNameProblems($from, $to->getMysqlPrefix(), 'target')];
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function stagingPairProblems(ModelsUser $from, ModelsUser $to): array
    {
        $problems = [];
        if ((int) $from->id === (int) $to->id) {
            $problems[] = [
                'field' => 'target',
                'code' => 'target_same_project',
                'message' => 'Cannot push to the same project.',
            ];
        }
        $paired = (int) $from->staging === (int) $to->id
            || (int) $to->staging === (int) $from->id;
        if (! $paired) {
            $problems[] = [
                'field' => 'target',
                'code' => 'target_not_staging_pair',
                'message' => "Projects '{$from->username}' and '{$to->username}' are not a staging pair.",
            ];
        }

        return $problems;
    }

    /**
     * Every selected table must name a database the source owns and a table that
     * database holds, checked before the push is queued.
     *
     * @param  list<array{database: string, name: string}>  $tables
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function tableProblems(ModelsUser $source, array $tables, Tables $sourceTables): array
    {
        $owned = $source->mysqlDatabases()->pluck('database')->all();
        $known = [];
        $problems = [];

        foreach ($tables as $selection) {
            $database = is_array($selection) ? ($selection['database'] ?? null) : null;
            $table = is_array($selection) ? ($selection['name'] ?? null) : null;
            if (! is_string($database) || ! is_string($table)) {
                continue;
            }

            if (! in_array($database, $owned, true)) {
                $problems[] = self::tableProblem('database_not_found', "The source project does not own database '{$database}'.");

                continue;
            }

            $known[$database] ??= $sourceTables->names($database);
            if (! in_array($table, $known[$database], true)) {
                $problems[] = self::tableProblem('table_not_found', "Table '{$database}.{$table}' does not exist in the source project.");
            }
        }

        return $problems;
    }

    /**
     * @return array{field: string, code: string, message: string}
     */
    private static function tableProblem(string $code, string $message): array
    {
        return [
            'field' => 'tables',
            'code' => $code,
            'message' => $message,
        ];
    }

    private function pauseAppForCopy(Project $project): void
    {
        $project->copyVolumesForClone()?->pauseForCopy();
    }

    private function resumeAppAfterCopy(Project $project): void
    {
        $project->copyVolumesForClone()?->resumeAfterCopy();
    }

    private function resumeSourceAfterCopy(Project $project): void
    {
        $project->copyVolumesForClone()?->resumeSourceAfterCopy();
    }

    private function prepareVolumes(Project $project, ?string $composeDir = null): void
    {
        $volumes = $project->copyVolumesForClone();
        if ($volumes === null) {
            return;
        }
        $volumes->prepareVolumes($composeDir);
    }

    private function countVolumeDataDirs(Project $project): int
    {
        return $project->copyVolumesForClone()?->countVolumeDataDirs() ?? 0;
    }

    private function detectAppPort(Project $project): ?int
    {
        $runtime = $project->runtime();
        if (! $runtime instanceof Dind) {
            return null;
        }

        $path = (new Paths($runtime))->composeFileForPorts();
        if (! is_file($path)) {
            return null;
        }

        $ports = DetectAppPort::detectAllPorts($path);
        if (! empty($ports['primary'])) {
            return (int) $ports['primary'];
        }

        return DetectAppPort::detectPrimaryPort($path);
    }

    private function resumeBoth(Project $fromProject, Project $toProject): void
    {
        $this->resumeSourceAfterCopy($fromProject);
        $this->resumeAppAfterCopy($toProject);
    }

    private function markPushCompleted(ModelsUser $to): void
    {
        $to->mergeAsyncStatus(['push' => 'completed']);
        $to->setDetails(['error' => null]);
        $to->save();
    }

    private function markPushFailed(ModelsUser $to, string $error): void
    {
        $to->mergeAsyncStatus(['push' => 'failed']);
        $to->setDetails(['error' => $error]);
        $to->save();
    }

    /**
     * @param  list<string>  $cmd
     * @param  list<int>  $alsoAccepted  exit statuses that are not a failure here
     */
    private function runPushProcess(array $cmd, string $context, array $alsoAccepted = []): void
    {
        $process = $this->system->runProcess($cmd, [], self::PROCESS_TIMEOUT_SECONDS);

        if ($process->isSuccessful() || in_array($process->getExitCode(), $alsoAccepted, true)) {
            return;
        }

        $output = trim($process->getErrorOutput().' '.$process->getOutput());
        throw new \RuntimeException(
            $output !== '' ? "{$context}: {$output}" : $context
        );
    }

    private function pathIsDirectoryAsRoot(string $path): bool
    {
        return $this->system->runProcess(Privileged::files()->isDirectory($path))->isSuccessful();
    }

    private function pathExistsAsRoot(string $path): bool
    {
        return $this->system->runProcess(Privileged::files()->exists($path))->isSuccessful();
    }

    /**
     * @return list<string>
     */
    private function listDockerVolumeEntriesAsRoot(string $volumesDir): array
    {
        $process = $this->system->runProcess(Privileged::files()->listNames($volumesDir));
        if (! $process->isSuccessful()) {
            return [];
        }

        $entries = [];
        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '' || $entry === 'metadata.db') {
                continue;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    private function duBytesAsRoot(string $path): int
    {
        if (! $this->pathIsDirectoryAsRoot($path) && ! $this->pathExistsAsRoot($path)) {
            return 0;
        }

        $process = $this->system->runProcess(Privileged::files()->diskUsageInBytes($path));
        if (! $process->isSuccessful()) {
            return 0;
        }

        $line = trim($process->getOutput());
        if ($line === '') {
            return 0;
        }

        $parts = preg_split('/\s+/', $line);

        return isset($parts[0]) ? (int) $parts[0] : 0;
    }

    private function assertPushDiskSpace(
        Project $fromProject,
        string $fromHome,
        string $toHome,
        bool $isDindDest,
    ): void {
        $required = $this->homeBytesToPush($fromHome, $isDindDest);
        $required += $this->volumeBytesToPush($fromProject, $fromHome);
        $availableBytes = $this->availableBytesOn($toHome);

        if ($required > $availableBytes) {
            throw new \RuntimeException(
                'Insufficient disk space on target for push (required '
                .$this->formatBytes($required)
                .', available '
                .$this->formatBytes($availableBytes)
                .').'
            );
        }
    }

    private function homeBytesToPush(string $fromHome, bool $isDindDest)
    {
        $required = 0;
        $skipHomeEntries = ['.incoming', '.pre-push', CopyVolumes::STAGING];
        if ($isDindDest) {
            $skipHomeEntries[] = 'docker';
        }

        $listProcess = $this->system->runProcess(Privileged::files()->listAllNames($fromHome));
        if ($listProcess->isSuccessful()) {
            foreach (preg_split('/\R/', trim($listProcess->getOutput())) ?: [] as $entry) {
                $entry = trim($entry);
                if ($entry === '' || in_array($entry, $skipHomeEntries, true)) {
                    continue;
                }
                $required += $this->duBytesAsRoot($fromHome.'/'.$entry);
            }
        }

        return $required;
    }

    private function volumeBytesToPush(Project $fromProject, string $fromHome)
    {
        $required = 0;
        $sourceVolumeDataCount = $this->countVolumeDataDirs($fromProject);
        if ($sourceVolumeDataCount > 0) {
            $srcVolumes = $fromHome.'/docker/volumes';
            if ($this->pathIsDirectoryAsRoot($srcVolumes)) {
                foreach ($this->listDockerVolumeEntriesAsRoot($srcVolumes) as $entry) {
                    $srcData = "{$srcVolumes}/{$entry}/_data";
                    if ($this->pathIsDirectoryAsRoot($srcData)) {
                        $required += $this->duBytesAsRoot($srcData);
                    }
                }
            }
        }

        return $required;
    }

    private function availableBytesOn(string $toHome)
    {
        $dfProcess = $this->system->runProcess(Privileged::files()->diskFree($toHome));
        if (! $dfProcess->isSuccessful()) {
            throw new \RuntimeException('Could not determine available disk space on target home.');
        }

        $lines = preg_split('/\R/', trim($dfProcess->getOutput())) ?: [];
        $dataLine = $lines[count($lines) - 1] ?? '';
        $parts = preg_split('/\s+/', trim($dataLine));
        $availableKb = isset($parts[3]) ? (int) $parts[3] : 0;

        return $availableKb * 1024;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1).' GiB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MiB';
        }

        return $bytes.' B';
    }

    private function homeSwap(string $toHome): HomeSwap
    {
        return new HomeSwap($this->system, rtrim($toHome, '/'), self::PROCESS_TIMEOUT_SECONDS);
    }

    private function cleanupIncomingDir(string $incomingDir): void
    {
        if ($this->pathIsDirectoryAsRoot($incomingDir)
            || $this->pathExistsAsRoot($incomingDir)) {
            $this->runPushProcess(
                Privileged::files()->removeTree($incomingDir),
                'Failed to remove .incoming directory'
            );
        }
    }

    /**
     * Once the target runs the pushed app, nothing is rolled back any more: a
     * cleanup step that fails is logged and named in the push's warnings.
     *
     * @return list<string>
     */
    private function cleanupPushSuccess(Project $toProject, string $prePushDir, string $incomingDir, string $rollbackDir): array
    {
        return array_values(array_filter([
            $this->cleanupAfterCommit($prePushDir, fn () => $this->removePrePushDir($prePushDir)),
            $this->cleanupAfterCommit($incomingDir, fn () => $this->cleanupIncomingDir($incomingDir)),
            $this->cleanupAfterCommit($rollbackDir, fn () => $this->removeRollbackDir($rollbackDir)),
            $this->cleanupAfterCommit(
                'the volume data kept aside',
                fn () => $toProject->copyVolumesForClone()?->discardVolumeBackups(),
            ),
        ]));
    }

    private function cleanupAfterCommit(string $leftover, callable $cleanup): ?string
    {
        try {
            $cleanup();
        } catch (\Throwable $e) {
            Log::warning('Cleanup after a completed push failed', [
                'leftover' => $leftover,
                'exception' => $e->getMessage(),
            ]);

            return "The push was applied, but removing {$leftover} failed: {$e->getMessage()}";
        }

        return null;
    }

    private function removePrePushDir(string $prePushDir): void
    {
        if ($this->pathIsDirectoryAsRoot($prePushDir)
            || $this->pathExistsAsRoot($prePushDir)) {
            $this->runPushProcess(
                Privileged::files()->removeTree($prePushDir),
                'Failed to remove .pre-push directory after successful push'
            );
        }
    }
}
