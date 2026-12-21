<?php

namespace App\Lib\Project;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\DeployAlreadyRunningException;
use App\Exceptions\DeployBusyException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Jobs\CopyProject;
use App\Jobs\CreateStaging;
use App\Jobs\FillProject;
use App\Jobs\RestoreBackupInto;
use App\Lib\Backup\BackupUse;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Domains\MainDomainRename;
use App\Lib\Limits\CreateLock;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Lib\Task\ProcessTreeKiller;
use App\Lib\Task\TaskCanceller;
use App\Lib\Task\TaskReconciler;
use App\Models\Task;
use App\Models\User;
use App\Support\JobBudget;
use App\System;
use App\System\Project\CrontabLock;
use App\System\Projects;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Deleting a project never overlaps a job on its account: queued jobs are cancelled first, a running one refuses the
 * delete, and the deploy lock held throughout refuses a deploy, rebuild or push that arrives meanwhile.
 * A rename of its main domain refuses it as well.
 * A new project being made from this one (a copy, a restore into a new project) refuses it too, queued or running, and
 * so does a fill of another project with a copy of this one. The name stays refused to a new project until the delete
 * has ended ({@see NameBeingDeleted}).
 */
class ProjectDeleter
{
    /** The longest a job may run (its $timeout); a cancelled one older than that is gone. */
    private const STOPPING_WINDOW_SECONDS = JobBudget::SECONDS;

    /** The create locks a change of these rows holds while it writes, with what a busy answer calls them. */
    private const CHANGES_WAITED_FOR = [
        'sftp_accounts' => 'SFTP accounts',
        'ftp_accounts' => 'FTP accounts',
        'mysql_databases' => 'MySQL databases',
        'mysql_users' => 'MySQL users',
        'pgsql_databases' => 'PostgreSQL databases',
        'pgsql_users' => 'PostgreSQL users',
    ];

    private TaskCanceller $canceller;

    private ApiAccess $apiAccess;

    private PublicRoutingGrants $publicRouting;

    private DeletedProjectCleanup $cleanup;

    /** @var callable(Task): ?bool */
    private $inQueue;

    /**
     * @param  null|callable(Task): ?bool  $inQueue  whether a task's job is still queued or
     *                                               reserved by a worker; {@see TaskReconciler::queueCheck()} by default
     */
    public function __construct(
        ?TaskCanceller $canceller = null,
        ?callable $inQueue = null,
        ?ApiAccess $apiAccess = null,
        ?PublicRoutingGrants $publicRouting = null,
        ?DeletedProjectCleanup $cleanup = null,
    ) {
        $this->canceller = $canceller ?? new TaskCanceller(new ProcessTreeKiller(new System));
        $this->inQueue = $inQueue ?? TaskReconciler::queueCheck();
        $this->apiAccess = $apiAccess ?? new ApiAccess;
        $this->publicRouting = $publicRouting ?? new PublicRoutingGrants;
        $this->cleanup = $cleanup ?? new DeletedProjectCleanup;
    }

    /**
     * A lock held elsewhere is reported as the task holding it, when a task does.
     *
     * @param  bool  $keepBackups  keep the project's completed backups, without a project ({@see System\Project::destroy()})
     * @return list<int> the ids of the backups kept
     *
     * @throws ProjectBusyException
     * @throws ProblemException 409 `crontab_busy` when a change of the project's cron jobs does not finish in time
     * @throws ProjectBusyException when a change of its SFTP accounts does not finish in time
     * @throws BackupContainerReadOnlyException before anything is cancelled or torn down
     */
    public function delete(User $user, bool $keepBackups = false): array
    {
        try {
            $lock = DeployLock::acquireFor($user->username, DeployLock::HOLDER_DELETE);
        } catch (DeployAlreadyRunningException) {
            $this->assertIdle($user, lockHeldElsewhere: true);
            throw ProjectBusyException::lockHeld($user->username);
        }

        try {
            $deleting = NameBeingDeleted::hold($user->username);
        } catch (\Throwable $e) {
            $lock->release();
            throw $e;
        }

        try {
            self::waitForCronChangeInFlight($user);
            self::waitForAccountChangesInFlight($user);
            MainDomainRename::assertNotRunning($user);
            $this->assertIdle($user);
            $user->project()->assertDeletable();
            $user->project()->assertBackupsDeletable($keepBackups);
            $this->cancelQueued($user);
            $this->assertIdle($user);
            $this->releaseApiAccess($user);
            $this->removeFromApiAccessScopes($user);
            $this->publicRouting->forget($user->username);
            $kept = $this->destroy($user, $keepBackups);
            $this->cleanup->forget($user->username);

            return $kept;
        } finally {
            $lock->release();
            $deleting->release();
        }
    }

    /** A cron change started before the delete lock lands now; one after it is refused, so none recreates the crontab. */
    private static function waitForCronChangeInFlight(User $user): void
    {
        CrontabLock::hold($user->username, static fn (): null => null);
    }

    /**
     * An SFTP, FTP or database change writing before the delete lock lands first; one after it is refused, so none
     * writes a login, database or user back once the delete removes them.
     *
     * @throws ProjectBusyException when such a change does not finish in time, before anything is removed
     */
    private static function waitForAccountChangesInFlight(User $user): void
    {
        foreach (self::CHANGES_WAITED_FOR as $kind => $rows) {
            try {
                CreateLock::block($user, $kind, static fn (): null => null);
            } catch (LockTimeoutException) {
                throw ProjectBusyException::changing($user->username, $rows);
            }
        }
    }

    /**
     * For a request that adds a row of the project, which a delete would leave behind.
     *
     * @throws ProjectBusyException while the project is being deleted, and once it is gone
     */
    public static function assertNotDeleting(User $user): void
    {
        if (DeployLock::heldBy($user->username) === DeployLock::HOLDER_DELETE || NameBeingDeleted::isHeld($user->username)
            || ! User::query()->whereKey($user->getKey())->exists()) {
            throw ProjectBusyException::deleting($user->username);
        }
    }

    /**
     * Runs a container action of the project under its queue lock; one a delete refuses or undercuts fails as the delete
     * leaves the project.
     *
     * @param  callable(): array{stdout: string, stderr: string, exit_code: int}  $action
     * @return array{stdout: string, stderr: string, exit_code: int}
     *
     * @throws ProjectBusyException while the project is being deleted
     * @throws NotFoundException once it is gone
     */
    public static function containerAction(User $user, callable $action): array
    {
        $username = (string) $user->username;
        try {
            $result = app(ProjectRebuild::class)->whileIdle($user, $action);
        } catch (DeployBusyException|ProblemException $e) {
            self::assertNotLostToDelete($username);
            throw $e;
        }
        if ($result['exit_code'] !== 0) {
            self::assertNotLostToDelete($username);
        }

        return $result;
    }

    /**
     * @throws ProjectBusyException
     * @throws NotFoundException
     */
    private static function assertNotLostToDelete(string $username): void
    {
        if (DeployLock::heldBy($username) === DeployLock::HOLDER_DELETE) {
            throw ProjectBusyException::deleting($username);
        }
        if (! User::query()->where('username', $username)->exists()) {
            throw new NotFoundException('Project not found', User::class);
        }
    }

    /** @return list<int> the ids of the backups kept */
    protected function destroy(User $user, bool $keepBackups): array
    {
        return $user->project()->destroy($keepBackups);
    }

    /**
     * The account's Engine API allowance and token go with it. Nothing is applied: the lock this delete holds is the one
     * an apply would need, and the next firewall apply drops the rule anyway.
     */
    private function releaseApiAccess(User $user): void
    {
        try {
            $this->apiAccess->deny($user, apply: false);
        } catch (\Throwable $e) {
            $this->assertApiAccessReleased($user, $e);
            Log::warning("Could not remove the Engine API access of '{$user->username}': ".$e->getMessage());
        }
    }

    /**
     * An allowance that outlived its project would hand its token to the next
     * project created under the same name, so the delete stops instead.
     */
    private function assertApiAccessReleased(User $user, \Throwable $failure): void
    {
        if ($this->apiAccess->entryFor($user) === null) {
            return;
        }

        throw new \RuntimeException(
            "Could not remove the Engine API access of '{$user->username}', so the project was not deleted: ".$failure->getMessage(),
            0,
            $failure,
        );
    }

    /**
     * An allowance still naming this project would hand the name to the token
     * its next rotation mints; when it cannot be taken out, the delete stops.
     */
    private function removeFromApiAccessScopes(User $user): void
    {
        try {
            $this->apiAccess->removeFromScopes($user->username);
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "Could not remove '{$user->username}' from the Engine API scope of other projects, so the project was not deleted: ".$e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * @param  bool  $lockHeldElsewhere  the account's deploy lock is held, so not by this delete
     *
     * @throws ProjectBusyException
     */
    private function assertIdle(User $user, bool $lockHeldElsewhere = false): void
    {
        $this->assertNoTaskRunning($user, $lockHeldElsewhere);
        $this->assertNoCancelledTaskStopping($user, $lockHeldElsewhere);
        $this->assertNoNewProjectReading($user);
        Projects::assertNoPushInPair($user);
    }

    /**
     * A restore into a new project reads one of this project's backups, and a project copy or a fill of another project
     * reads its home, databases and the backup it takes of them, all of which the delete removes. Their tasks belong to
     * the other project, so the delete is refused while one is queued or running rather than cancelling it with this
     * project's own tasks. A restore-into still creating its project has no task yet, only its hold on the backup.
     *
     * @throws ProjectBusyException
     */
    private function assertNoNewProjectReading(User $user): void
    {
        $reader = Task::query()
            ->where('username', '!=', $user->username)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->where(static function (Builder $query) use ($user): void {
                $query->where(static function (Builder $restore) use ($user): void {
                    $restore->where('job_type', RestoreBackupInto::class)
                        ->where('details->source', $user->username);
                })->orWhere(static function (Builder $copy) use ($user): void {
                    $copy->whereIn('job_type', [CopyProject::class, FillProject::class])
                        ->where('details->from', $user->username);
                });
            })
            ->orderBy('id')
            ->first();
        if ($reader !== null) {
            throw ProjectBusyException::taskRunning($user->username, $reader);
        }
        foreach ($user->backups()->pluck('id') as $backupId) {
            if (BackupUse::isReservedForRestoreInto((int) $backupId)) {
                throw ProjectBusyException::restoreIntoStarting($user->username);
            }
        }
    }

    /**
     * @throws ProjectBusyException
     */
    private function assertNoTaskRunning(User $user, bool $lockHeldElsewhere): void
    {
        $running = $this->tasksOf($user)
            ->where('status', Task::STATUS_RUNNING)
            ->orderBy('id')
            ->get()
            ->first(static fn (Task $task): bool => self::stillWorking($task, $lockHeldElsewhere));
        if ($running !== null) {
            throw self::deployCancelRequested($running)
                ? ProjectBusyException::taskStopping($user->username, $running)
                : ProjectBusyException::taskRunning($user->username, $running);
        }
    }

    /** A cancel of a running deploy marks its log at once and leaves the task running until the pipeline stops. */
    private static function deployCancelRequested(Task $task): bool
    {
        if (! $task->isDeploy() || ! is_string($task->username)) {
            return false;
        }
        $logger = DeployLogger::current($task->username);

        return $logger !== null && $logger->isCancelled() && ! $logger->isFinished();
    }

    /**
     * A cancel marks the task at once; its job may still be at work.
     *
     * @throws ProjectBusyException
     */
    private function assertNoCancelledTaskStopping(User $user, bool $lockHeldElsewhere): void
    {
        $cancelled = $this->tasksOf($user)
            ->where('status', Task::STATUS_CANCELLED)
            ->whereNotNull('job_id')
            ->where('cancelled_at', '>=', now()->subSeconds(self::STOPPING_WINDOW_SECONDS))
            ->orderBy('id')
            ->get();
        foreach ($cancelled as $task) {
            if (self::stillWorking($task, $lockHeldElsewhere) && ($this->inQueue)($task) === true) {
                throw ProjectBusyException::taskStopping($user->username, $task);
            }
        }
    }

    /**
     * A task whose worker died is stopped, though its row may say running and its queue row stays reserved for a day;
     * unless the lock is held elsewhere, since a build that worker started may be what holds it.
     */
    private static function stillWorking(Task $task, bool $lockHeldElsewhere): bool
    {
        return $lockHeldElsewhere || ! TaskReconciler::workerGone($task);
    }

    /**
     * A task that cannot be cancelled was taken by a worker since the idle check, so it is re-run; the caller runs it once
     * more after, for a task a worker took before this listed the queued ones.
     *
     * @throws ProjectBusyException
     */
    private function cancelQueued(User $user): void
    {
        $queued = $this->tasksOf($user)
            ->where('status', Task::STATUS_QUEUED)
            ->orderBy('id')
            ->get();
        foreach ($queued as $task) {
            if (! $this->canceller->cancelQueued($task)) {
                $this->assertIdle($user);
            }
        }
    }

    /**
     * The project's own tasks, and a staging copy or project copy reading from
     * it: a copy's task is the destination's, the source named in its details.
     *
     * @return Builder<Task>
     */
    private function tasksOf(User $user): Builder
    {
        return Task::query()->where(static function (Builder $query) use ($user): void {
            $query->where('username', $user->username)
                ->orWhere(static function (Builder $copy) use ($user): void {
                    $copy->where('job_type', CreateStaging::class)
                        ->where('details->source', $user->username);
                })
                ->orWhere(static function (Builder $copy) use ($user): void {
                    $copy->where('job_type', CopyProject::class)
                        ->where('details->from', $user->username);
                });
        });
    }
}
