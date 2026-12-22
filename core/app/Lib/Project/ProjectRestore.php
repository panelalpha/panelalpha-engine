<?php

namespace App\Lib\Project;

use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Jobs\RestoreBackupInto;
use App\Lib\Backup\BackupUse;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\Restore\LiveProjectSource;
use App\Lib\Project\Restore\RestoreSource;
use App\Models\Backup as BackupRecord;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Backup\RestoredDatabases;
use App\System\Projects;
use App\System\Services\Mysql\DatabaseCopyResult;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * A backup restored into a project of its own: the new account is provisioned,
 * the backup's items are restored into it, and the restored site is started on
 * the new project's domain. The project that owns the backup, and the backup
 * itself, are left as they were.
 *
 * The new project is of the source's kind. Each of the backup's databases is
 * restored into a database of the new project's, under its prefix
 * ({@see RestoredDatabases}), and what the restored files name of the source's
 * is pointed at the new project: a PHP hosting copy's document root and its
 * WordPress as a project copy does, a container copy's run file, environment
 * and files holding its database logins.
 */
class ProjectRestore
{
    public const string ACTION = 'restore_into';

    private const int MB = 1024 * 1024;

    private ?User $target = null;

    public function __construct(
        private readonly System $system,
        private readonly ProjectCreator $creator,
    ) {}

    /**
     * @throws ProblemException
     */
    private static function assertRestorable(BackupRecord $record): void
    {
        $record->loadMissing('items');
        if ($record->backupStatus() !== 'completed' || $record->items->isEmpty()) {
            throw ProblemException::conflict('backup', 'backup_not_completed', 'Backup is not complete');
        }
    }

    /**
     * A backup larger than the disk the new project is given would fill its quota part way through the restore, a PHP
     * hosting backup's home and databases as much as a container's files, volumes and databases. A limit of 0 is a real
     * zero, as on the quota: only UNLIMITED (and no limit at all) skips the check.
     *
     * @throws ProblemException
     */
    private static function assertFitsDiskLimit(BackupRecord $record, NewProjectInput $input): void
    {
        $limitMb = $input->params['disk_space_limit'] ?? null;
        if (! is_numeric($limitMb) || ResourceLimit::isUnlimited((int) $limitMb)) {
            return;
        }

        $sizeBytes = (int) $record->items->sum('size_bytes');
        $limitBytes = (int) $limitMb * self::MB;
        if ($sizeBytes <= $limitBytes) {
            return;
        }

        throw ProblemException::one(
            'disk_space_limit',
            'backup_exceeds_disk_limit',
            'This backup holds '.(int) ceil($sizeBytes / self::MB).' MB, more than the new project\'s disk limit of '
                .(int) $limitMb.' MB. Give the new project a larger disk limit, or -1 for none.',
            ['size_bytes' => $sizeBytes, 'limit_bytes' => $limitBytes],
        );
    }

    /**
     * The new project's MySQL databases limit holds for the databases the restore makes, counted as a database create
     * counts them, and is checked before the project is made.
     *
     * @throws ProblemException
     */
    private function assertFitsDatabaseLimit(RestoreSource $source, BackupRecord $record, NewProjectInput $input): void
    {
        $limit = $input->params['mysql_databases_limit'] ?? null;
        if (! is_numeric($limit)) {
            return;
        }
        $count = $this->restoredDatabases()->countedAgainstLimit($source, $record);
        if ($count === 0 || ResourceLimit::reached((int) $limit, $count - 1) === null) {
            return;
        }

        throw ProblemException::one(
            'mysql_databases_limit',
            'backup_exceeds_mysql_databases_limit',
            "This backup holds {$count} MySQL ".($count === 1 ? 'database' : 'databases').', more than the new project\'s '
                .'MySQL databases limit of '.(int) $limit.'. Give the new project a higher limit, or -1 for none.',
            ['databases' => $count, 'limit' => (int) $limit],
        );
    }

    /** The backup restore records its own failure on the new project rather than throwing it. */
    public static function assertRestored(User $target): void
    {
        if (($target->asyncStatus()['restore'] ?? null) !== 'failed') {
            return;
        }

        $error = $target->getDetails()['error'] ?? null;

        throw new RuntimeException(is_string($error) && $error !== '' ? $error : 'Restore failed.');
    }

    /**
     * The new project, created before the task so the caller can poll it.
     *
     * @throws ProblemException as {@see LiveProjectSource::of()}
     */
    public function queue(User $source, BackupRecord $record, NewProjectInput $input): Task
    {
        return $this->queueFrom(LiveProjectSource::of($source, $record, $this->system), $record, $input, $source);
    }

    /**
     * Refused with 409 `backup_deleting` while a delete of the backup is queued or running; a delete sent while this
     * runs is refused until the restore has finished ({@see BackupUse}).
     *
     * @param  ?User  $owner  the project the backup belongs to. A delete of it checks the backup's hold, which this takes
     *                        first, so whichever of the two comes second is refused.
     *
     * @throws ProblemException
     * @throws ProjectBusyException while $owner is being deleted
     */
    public function queueFrom(RestoreSource $source, BackupRecord $record, NewProjectInput $input, ?User $owner = null): Task
    {
        return BackupUse::restoringInto($record, function () use ($source, $record, $input, $owner): Task {
            if ($owner !== null) {
                ProjectDeleter::assertNotDeleting($owner);
            }
            $target = $this->createTarget($source, $record, $input);

            $task = Task::start(
                jobType: RestoreBackupInto::class,
                queue: 'default',
                username: $target->username,
                details: [
                    'source' => $source->username(),
                    'target' => $target->username,
                    'backup_id' => $record->id,
                    'action' => self::ACTION,
                ],
            );
            RestoreBackupInto::dispatch($record->id, $target->username)->attachTask($task);

            return $task;
        });
    }

    /** The same run for a caller that waits for it, like the CLI. */
    public function restoreNowFrom(RestoreSource $source, BackupRecord $record, NewProjectInput $input): User
    {
        $target = $this->createTarget($source, $record, $input);
        $this->restoreFrom($source, $record, $target);

        return $target->fresh() ?? $target;
    }

    public function target(): User
    {
        if ($this->target === null) {
            throw new RuntimeException('No project was created for this restore.');
        }

        return $this->target;
    }

    /**
     * A backup of a project that still exists, read as {@see LiveProjectSource} reads it; what refuses it fails $target.
     *
     * @param  (callable(string): void)|null  $log  each step, for the task running the restore
     */
    public function restore(User $source, BackupRecord $record, User $target, ?callable $log = null): void
    {
        try {
            $live = LiveProjectSource::queued($source, $record, $this->system);
        } catch (Throwable $e) {
            $this->markFailed($target, $e->getMessage());

            throw $e;
        }
        $this->restoreFrom($live, $record, $target, $log);
    }

    /** @param  (callable(string): void)|null  $log  each step, for the task running the restore; its job ends a failure with the error */
    public function restoreFrom(RestoreSource $source, BackupRecord $record, User $target, ?callable $log = null): void
    {
        $say = static function (string $line) use ($log): void {
            if ($log !== null) {
                $log($line);
            }
        };
        try {
            $say("Restoring backup #{$record->id} of {$source->username()} into the new project {$target->username}");
            $this->system->project($target)->provision();
            $restored = $this->restoredDatabases();
            $restored->refuseTakenNames($source, $record, $target);
            $databases = $restored->create($source, $target, $record);
            $source->restoreBackupInto($record, $this->system->project($target), $log);
            self::assertRestored($target);
            $say(Projects::isDind($target) ? 'Starting the restored app' : 'Serving the restored site');
            if (Projects::isDind($target)) {
                $this->start($source, $target, $databases);
            } else {
                $source->serveRestoredSite($target, $databases);
            }
            $this->publish($target);
            $source->settle($this->system->project($target));
            $this->markRestored($target);
            $say("Project {$target->username} is restored");
        } catch (Throwable $e) {
            $this->markFailed($target, $e->getMessage());

            throw $e;
        }
    }

    /** The create the new project goes through, of the source's kind ({@see RestoreSource::template()}). */
    private static function targetInput(RestoreSource $source, NewProjectInput $input): NewProjectInput
    {
        $params = $input->params;
        unset($params['template']);
        $template = $source->template();
        if ($template !== null) {
            $params['template'] = $template;
        }

        return new NewProjectInput($params, $input->nameField, $input->gitToken, $input->envVars, $input->stages, $input->recipe, $input->deployKey);
    }

    /**
     * The new project, of the source's kind and with its deploy fields, waiting for its restore: what a queued restore
     * answers before its task runs.
     *
     * @throws ValidationException
     * @throws ProblemException
     */
    public function createTarget(RestoreSource $source, BackupRecord $record, NewProjectInput $input): User
    {
        self::assertRestorable($record);
        self::assertFitsDiskLimit($record, $input);
        $this->assertFitsDatabaseLimit($source, $record, $input);
        $input = ProjectCreator::named($input);
        self::assertNameFree($input);
        $prefix = $input->params['username'].'_';
        Projects::assertCopiedNamesFit($source->mysqlPrefix(), $source->databases(), $source->mysqlUsers(), $prefix);
        $this->restoredDatabases()->assertCanCarry($source, $record, $prefix);

        $target = $this->creator->provisionForDeploy(self::targetInput($source, $input));
        $target->applyDeploySnapshot($source->deploySnapshot());
        $target->setDetails($source->siteProtection());
        $target->setDetails($source->secretsDetails((string) $target->username));
        $target->status = 'pending';
        $target->mergeAsyncStatus(['restore' => 'pending']);
        $target->save();

        return $this->target = $target;
    }

    /**
     * A taken name also makes every database name under its prefix taken: checked first, the refusal names the project
     * rather than one of its databases.
     *
     * @throws ProblemException 422 `name_taken`
     */
    private static function assertNameFree(NewProjectInput $input): void
    {
        $username = (string) ($input->params['username'] ?? '');
        if ($username !== '' && User::existsByUsername($username)) {
            throw ProblemException::one($input->nameField, 'name_taken', ProjectNameRefusal::taken($username));
        }
    }

    private function restoredDatabases(): RestoredDatabases
    {
        return new RestoredDatabases($this->system->mysql());
    }

    /**
     * Nothing deployed this account, so the restored files are what starts it; they arrive owned by
     * the source account and are handed to this one first, as a clone does, with the source's environment,
     * its generated login and its database logins made this project's.
     */
    public function start(RestoreSource $source, User $target, DatabaseCopyResult $databases): void
    {
        $project = $this->system->project($target);
        $project->fixPermissions();
        $source->repointCopiedFiles($project);
        $project->finishCopiedInstall();
        $project->renameCopiedDatabaseLogins([...$databases->databases, ...$databases->users]);

        if (! $project->hasUserApp()) {
            return;
        }

        $result = $project->startUserApp();
        if (($result['exit_code'] ?? 1) !== 0) {
            $output = trim($result['stderr'].' '.$result['stdout']);

            throw new RuntimeException(
                $output !== '' ? $output : 'Failed to start the restored application.'
            );
        }
    }

    /** The new project answers on its own domain: a detected port, then the domain's rules and vhost. */
    private function publish(User $target): void
    {
        $domain = $target->getMainDomain();
        if ($domain === null) {
            throw new RuntimeException("Project '{$target->username}' has no main domain.");
        }

        $project = $this->system->project($target);
        $project->syncGeneratedProxyRules();
        $project->domain($domain)->create();
    }

    /** As a failed deploy leaves a project: there to inspect or delete, with the reason in its error. */
    public function markFailed(User $target, string $error): void
    {
        $target->markRestoreFailed($error);
        $target->setDetails(['deployment_status' => 'failed']);
        self::leavePending($target);
        $target->save();
    }

    private function markRestored(User $target): void
    {
        $target->markDeploySucceeded();
        self::leavePending($target);
        $target->mergeAsyncStatus(['restore' => 'completed']);
        $target->save();
    }

    /** A status saved by someone else meanwhile, such as a suspension, is theirs and stays. */
    private static function leavePending(User $target): void
    {
        $status = User::query()->whereKey($target->getKey())->value('status') ?? $target->status;
        $target->status = $status === 'pending' ? 'active' : $status;
    }
}
