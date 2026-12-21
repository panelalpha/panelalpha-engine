<?php

namespace App\Lib\Task;

use App\Jobs\CopyProject;
use App\Jobs\CreateBackup;
use App\Jobs\CreateStaging;
use App\Jobs\DeleteBackup;
use App\Jobs\DeployProject;
use App\Jobs\PushState;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Jobs\RestoreStoredInto;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\ProcessIdentity;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Deployment\FailureRetention;
use Illuminate\Support\Facades\Log;

/**
 * Retire `running` tasks whose worker died, since nothing else writes their terminal status and task:prune skips
 * them. The queue is the evidence ({@see queueCheck()}), not the deploy log rollback deletes; it fails closed.
 */
final class TaskReconciler
{
    public const ORPHAN_MESSAGE = DeployLogger::INTERRUPTED_MESSAGE;

    private const GONE = ' stopped without finishing — the engine process running it is gone. '
        .'This usually means the host restarted or ran out of memory. ';

    public const BACKUP_INTERRUPTED = 'The backup'.self::GONE.'Run the backup again.';

    public const RESTORE_INTERRUPTED = 'The restore'.self::GONE.'Restore the backup again.';

    public const BACKUP_DELETE_INTERRUPTED = 'Deleting the backup'.self::GONE.'Delete the backup again.';

    public const STAGING_INTERRUPTED = 'The staging copy'.self::GONE.'Create the staging copy again.';

    public const PUSH_INTERRUPTED = 'The push'.self::GONE.'The target may already hold part of what was pushed: its files, '
        .'its databases or both. Check the target site before you push again.';

    public const RESTORE_INTO_INTERRUPTED = 'The restore into this project'.self::GONE
        .'Delete this project, then restore the backup or template into a new one.';

    public const COPY_INTERRUPTED = 'The copy into this project'.self::GONE.'Copy the source project again.';

    public const PUSH_ROLLED_BACK = 'The push'.self::GONE.'The target was put back as it was before the push. Push again.';

    public const PUSH_FINISHED = 'The engine process running the push stopped once the pushed files and databases were '
        .'in place; the push was finished afterwards.';

    public const RETIRED_ORPHANED = 'orphaned';

    public const RETIRED_CANCELLED = 'cancelled';

    /**
     * `$olderThanSeconds` spares a task between `markRunning()` and its job being pushed. A task whose recorded worker
     * is gone is past that point, so it is not spared and its project does not stay busy. Retired ids come back under
     * `cancelled` when the task's deploy log says it was cancelled, and under `orphaned` otherwise. `$username` limits
     * the sweep to one project.
     *
     * @param  null|callable(Task): ?bool  $isPending  overrides the queue check
     * @return array{orphaned: list<int>, cancelled: list<int>}
     */
    public static function reconcile(
        bool $dryRun = false,
        ?int $olderThanSeconds = null,
        ?callable $isPending = null,
        ?string $username = null,
    ): array {
        $query = Task::query()->where('status', Task::STATUS_RUNNING);
        if ($username !== null) {
            $query->where('username', $username);
        }
        $spareFrom = $olderThanSeconds !== null && $olderThanSeconds > 0 ? now()->subSeconds($olderThanSeconds) : null;

        $retired = [self::RETIRED_ORPHANED => [], self::RETIRED_CANCELLED => []];
        foreach ($query->get() as $task) {
            if ($spareFrom !== null && ($task->started_at === null || ! $task->started_at->lt($spareFrom)) && ! self::workerGone($task)) {
                continue;
            }
            $kind = self::retireOrWarn($task, $dryRun, $isPending);
            if ($kind !== null) {
                $retired[$kind][] = (int) $task->id;
            }
        }

        if (! $dryRun) {
            self::dropRowsOfCancelledDeadWorkers();
        }

        return $retired;
    }

    /**
     * One task that cannot be read or retired is logged and left for the next run, so it does not stop the sweep for
     * every task after it.
     *
     * @param  null|callable(Task): ?bool  $isPending
     */
    private static function retireOrWarn(Task $task, bool $dryRun, ?callable $isPending): ?string
    {
        try {
            return self::retire($task, $dryRun, $isPending);
        } catch (\Throwable $e) {
            Log::warning('Could not reconcile task '.$task->id.' ('.$task->job_type.'): '.$e->getMessage());

            return null;
        }
    }

    /**
     * How the task is to be retired, or null to leave it; outside a dry run it is, along with
     * a dead worker's queue row.
     *
     * @param  null|callable(Task): ?bool  $isPending
     */
    private static function retire(Task $task, bool $dryRun, ?callable $isPending): ?string
    {
        $latest = self::deployLogOf($task);
        if (! $dryRun && self::workerGone($task) && ($latest['status'] ?? null) === DeployLogger::STATUS_RUNNING) {
            $latest = self::closeTheDeadWorkersLog($task) ?? $latest;
        }
        $decision = self::decide($task, $latest, $isPending);

        if ($decision === null) {
            return null;
        }
        $kind = self::logWasCancelled($latest) ? self::RETIRED_CANCELLED : self::RETIRED_ORPHANED;
        if ($dryRun) {
            return $kind;
        }

        self::apply($task, $decision, $latest);
        if (self::workerGone($task)) {
            TaskJobQueue::dropReservedJob($task);
        }

        return $kind;
    }

    /**
     * A deploy whose worker died (a reboot, an OOM kill) is closed as failed with {@see DeployLogger::INTERRUPTED_MESSAGE}
     * before its task is judged, and the task takes that verdict, so the task and its log agree. Null when the log
     * stays open: a child still holds its lock.
     *
     * @return array<string, mixed>|null
     */
    private static function closeTheDeadWorkersLog(Task $task): ?array
    {
        try {
            if (DeployLogger::settleOrphaned((string) $task->username) === null) {
                return null;
            }
        } catch (\Throwable $e) {
            Log::warning('Could not close the deploy log of task '.$task->id.' ('.$task->username.'): '.$e->getMessage());

            return null;
        }

        return self::deployLogOf($task);
    }

    /**
     * A task cancelled after its worker died is terminal, so reconcile() skips it, but its reserved row is as
     * stale. Rows older than a day have been failed by a worker at retry_after already.
     */
    private static function dropRowsOfCancelledDeadWorkers(): void
    {
        $cancelled = Task::query()
            ->where('status', Task::STATUS_CANCELLED)
            ->whereNotNull('job_id')
            ->where('cancelled_at', '>=', now()->subDay())
            ->get();
        foreach ($cancelled as $task) {
            if (self::workerGone($task)) {
                TaskJobQueue::dropReservedJob($task);
            }
        }
    }

    /**
     * The status this task should have, or null to leave it running. A terminal deploy log is adopted whatever the
     * queue says; otherwise a dead worker or a job gone from the queue cancels it, and an unknown queue leaves it.
     *
     * @param  array<string, mixed>|null  $latest  the deploy log, when one is readable
     * @param  null|callable(Task): ?bool  $isPending
     */
    public static function decide(Task $task, ?array $latest, ?callable $isPending = null): ?string
    {
        if ($latest !== null && ($latest['status'] ?? null) !== DeployLogger::STATUS_RUNNING) {
            return match ($latest['status']) {
                DeployLogger::STATUS_SUCCESS, DeployLogger::STATUS_PARTIAL, DeployLogger::STATUS_WAITING => Task::STATUS_COMPLETED,
                DeployLogger::STATUS_CANCELLED => Task::STATUS_CANCELLED,
                default => Task::STATUS_FAILED,
            };
        }

        if (self::workerGone($task)) {
            return self::childHoldsTheDeployLock($task, $latest) ? null : Task::STATUS_CANCELLED;
        }

        $pending = ($isPending ?? self::queueCheck())($task);

        return $pending === false ? Task::STATUS_CANCELLED : null;
    }

    /**
     * A child the dead worker started may still hold its deploy's lock; the log is closed
     * with a verdict once that ends.
     *
     * @param  array<string, mixed>|null  $latest
     */
    private static function childHoldsTheDeployLock(Task $task, ?array $latest): bool
    {
        return $latest !== null && DeployLogger::isLockedFor((string) $task->username);
    }

    /**
     * @param  array<string, mixed>|null  $latest
     */
    private static function apply(Task $task, string $status, ?array $latest): void
    {
        if ($status === Task::STATUS_COMPLETED) {
            $task->markCompleted();
            Log::warning('Task '.$task->id.' for '.$task->username
                .' was reconciled to completed from its deploy log.');

            return;
        }

        if ($status === Task::STATUS_FAILED) {
            self::recordOnTheCreatedProject($task, self::failWithTheLogsReason($task, $latest));

            return;
        }

        if (self::logWasCancelled($latest)) {
            self::cancelAsTheLogWas($task);

            return;
        }

        $settled = self::settleInterruptedPush($task);
        if ($settled === 'completed') {
            $task->details = array_merge($task->details ?? [], ['reconciled' => self::PUSH_FINISHED]);
            $task->markCompleted();
            Log::warning('Task '.$task->id.' for '.$task->username.' stopped once its push was in place; the push was finished.');

            return;
        }

        $message = $settled === 'rolled_back' ? self::PUSH_ROLLED_BACK : self::interruptedMessage($task);
        if ($task->job_type === PushState::class && $settled !== 'rolled_back') {
            self::failCutOffPush($task, $message);

            return;
        }
        self::retireWithoutVerdict($task, $message);
        self::recordOnTheCreatedProject($task, $message);
        self::failWhatTheJobWasWriting($task, $message);
    }

    /** A push may have changed its target before it was cut off; cancelled would read as nothing happened. */
    private static function failCutOffPush(Task $task, string $message): void
    {
        $task->markFailed($message);
        self::failWhatTheJobWasWriting($task, $message);
    }

    /** Why a task whose worker died stopped, in the words of the job it ran: a backup has nothing to deploy again. */
    public static function interruptedMessage(Task $task): string
    {
        return match ($task->job_type) {
            CreateBackup::class => self::BACKUP_INTERRUPTED,
            RestoreBackup::class => self::RESTORE_INTERRUPTED,
            DeleteBackup::class => self::BACKUP_DELETE_INTERRUPTED,
            CreateStaging::class => self::STAGING_INTERRUPTED,
            PushState::class => self::PUSH_INTERRUPTED,
            RestoreBackupInto::class, RestoreStoredInto::class => self::RESTORE_INTO_INTERRUPTED,
            CopyProject::class => self::COPY_INTERRUPTED,
            default => self::ORPHAN_MESSAGE,
        };
    }

    /**
     * A backup, staging or push job that died with its worker never ran its own failed(), so what it was writing would
     * stay `running` for good and block deletes, new copies or pushes. Its failed() runs now: the backup row records
     * the failure, a staging copy is recorded failed, its source resumed and the half-made destination removed; a push
     * target is recorded failed and both projects resumed.
     */
    private static function failWhatTheJobWasWriting(Task $task, string $message): void
    {
        try {
            $job = self::jobOf($task);
            $job?->failed(new \RuntimeException($message));
        } catch (\Throwable $e) {
            Log::warning('Could not close what task '.$task->id.' ('.$task->job_type.') was writing: '.$e->getMessage());

            return;
        }
        if ($job !== null) {
            Log::warning('Task '.$task->id.' ('.$task->job_type.') stopped without finishing; what it was writing was recorded failed.');
        }
    }

    /** The job a retired backup, restore, copy, staging or push task ran, rebuilt from the task's own details; null for any other task. */
    private static function jobOf(Task $task): CreateBackup|RestoreBackup|RestoreBackupInto|DeleteBackup|CreateStaging|PushState|CopyProject|null
    {
        $details = $task->details ?? [];
        $backupId = $details['backup_id'] ?? null;

        return match ($task->job_type) {
            CreateBackup::class => is_int($backupId) ? new CreateBackup($backupId) : null,
            RestoreBackup::class => is_int($backupId) ? new RestoreBackup($backupId) : null,
            DeleteBackup::class => is_int($backupId) ? new DeleteBackup($backupId) : null,
            CreateStaging::class => self::stagingJobOf($task),
            PushState::class => self::pushJobOf($task),
            RestoreBackupInto::class => self::restoreIntoJobOf($task),
            CopyProject::class => self::copyJobOf($task),
            default => null,
        };
    }

    /** Only while its project is the one the task was started for, and its restore has not settled. */
    private static function restoreIntoJobOf(Task $task): ?RestoreBackupInto
    {
        $backupId = $task->details['backup_id'] ?? null;
        $target = self::projectTheTaskMade($task, $task->details['target'] ?? $task->username);
        if (! is_int($backupId) || $target === null) {
            return null;
        }

        return new RestoreBackupInto($backupId, $target->username);
    }

    /** Only while the copy is the project the task was started for: a later project under the name is not. */
    private static function copyJobOf(Task $task): ?CopyProject
    {
        $copy = self::projectTheTaskMade($task, $task->details['username'] ?? $task->username);
        $from = $task->details['from'] ?? null;
        $source = is_string($from) && $from !== '' ? User::findByUsername($from) : null;
        if ($copy === null || $source === null) {
            return null;
        }

        return new CopyProject((int) $source->getKey(), (int) $copy->getKey(), (bool) ($task->details['copy_databases'] ?? true));
    }

    private static function projectTheTaskMade(Task $task, mixed $username): ?User
    {
        if (! is_string($username) || $username === '') {
            return null;
        }
        $user = User::findByUsername($username);
        $queuedAt = $task->queued_at ?? $task->started_at;

        return $user === null || ($queuedAt !== null && $user->created_at->gt($queuedAt)) ? null : $user;
    }

    /** @return 'completed'|'rolled_back'|null */
    private static function settleInterruptedPush(Task $task): ?string
    {
        if ($task->job_type !== PushState::class) {
            return null;
        }
        try {
            $job = self::pushJobOf($task);

            return $job === null ? null : app(System::class)->projects()->settleInterruptedPush($job->toUsername);
        } catch (\Throwable $e) {
            Log::warning('Could not settle the push of task '.$task->id.': '.$e->getMessage());

            return null;
        }
    }

    /** Only while its target still reads the push as running: a push that settled since is left as it ended. */
    private static function pushJobOf(Task $task): ?PushState
    {
        $details = $task->details ?? [];
        $source = $details['source'] ?? null;
        $target = $details['target'] ?? $task->username;
        if (! is_string($source) || $source === '' || ! is_string($target) || $target === '') {
            return null;
        }
        $from = self::projectTheTaskMade($task, $source);
        $to = self::projectTheTaskMade($task, $target);
        if ($from === null || $to === null || ($to->asyncStatus()['push'] ?? null) !== 'running') {
            return null;
        }

        return new PushState(
            $from->username,
            $to->username,
            (bool) ($details['files'] ?? true),
            (bool) ($details['databases'] ?? true),
            is_array($details['tables'] ?? null) ? $details['tables'] : null,
        );
    }

    /**
     * Retires a running task whose recorded worker is gone (a core restart, an OOM kill) now, as the scheduled sweep
     * would a few minutes later; false when the worker still runs, none was recorded, or a child of it still holds the
     * deploy lock.
     */
    public static function retireIfWorkerGone(Task $task): bool
    {
        if ($task->status !== Task::STATUS_RUNNING || ! self::workerGone($task)) {
            return false;
        }

        return self::retireOrWarn($task, false, static fn (Task $t): bool => false) !== null;
    }

    /** Only while its destination is still the pending copy this task made: a later project under the name is not. */
    private static function stagingJobOf(Task $task): ?CreateStaging
    {
        $dest = $task->details['dest'] ?? $task->username;
        if (! is_string($dest) || $dest === '') {
            return null;
        }
        $user = User::findByUsername($dest);
        $queuedAt = $task->queued_at ?? $task->started_at;
        if ($user === null || $user->status !== 'pending' || ($queuedAt !== null && $user->created_at->gt($queuedAt))) {
            return null;
        }

        return new CreateStaging($dest, (int) $user->getKey(), (bool) ($task->details['copy_databases'] ?? true));
    }

    /**
     * A create whose first deploy died with its worker (a reboot, an OOM kill) never reached the workflow's own
     * failure handling, so the project would read as a working one with nothing in it. It is recorded failed as a
     * failed first deploy is, unless it already served; a project created again under the name after the task is not
     * the one it deployed.
     */
    private static function recordOnTheCreatedProject(Task $task, string $message): void
    {
        if ($task->job_type !== DeployProject::class || ! is_string($task->username) || $task->username === '') {
            return;
        }
        try {
            $user = User::findByUsername($task->username);
        } catch (\Throwable $e) {
            Log::warning('Could not read project '.$task->username.' to record its interrupted first deploy: '.$e->getMessage());

            return;
        }
        $queuedAt = $task->queued_at ?? $task->started_at;
        if ($user === null || ($queuedAt !== null && $user->created_at->gt($queuedAt))) {
            return;
        }
        FailureRetention::retainAfterDeployCancelled($user, $message);
        if ($user->getDeploymentStatus() === 'failed') {
            Log::warning('Project '.$task->username.' was recorded failed: its first deploy (task '.$task->id.') stopped without finishing.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $latest
     */
    private static function logWasCancelled(?array $latest): bool
    {
        return ($latest['status'] ?? null) === DeployLogger::STATUS_CANCELLED;
    }

    private static function cancelAsTheLogWas(Task $task): void
    {
        $task->markCancelled();
        Log::warning('Task '.$task->id.' for '.$task->username
            .' was reconciled to cancelled from its deploy log.');
    }

    /**
     * @param  array<string, mixed>|null  $latest
     */
    private static function failWithTheLogsReason(Task $task, ?array $latest): string
    {
        $reason = $latest['error'] ?? null;
        $reason = is_string($reason) && $reason !== '' ? $reason : self::ORPHAN_MESSAGE;
        $task->markFailed($reason);

        return $reason;
    }

    /**
     * Interrupted with no verdict anywhere, so none is invented: `cancelled` is what this
     * engine already means by "stopped without a verdict".
     */
    private static function retireWithoutVerdict(Task $task, string $message): void
    {
        $task->details = array_merge($task->details ?? [], ['reconciled' => $message]);
        $task->markCancelled();
        Log::warning('Task '.$task->id.' for '.$task->username
            .' was retired: its job is no longer in the queue and nothing finished it.');
    }

    /**
     * Whether this task's worker died, which retires it though its job stays reserved for a day; false when none
     * was recorded. Workers and this sweep share the core container, so the pid is read from the same process table.
     */
    public static function workerGone(Task $task): bool
    {
        $worker = $task->details[Task::WORKER] ?? null;
        if (! is_array($worker) || ! is_int($worker['pid'] ?? null) || ! is_string($worker['start'] ?? null)) {
            return false;
        }

        return ! ProcessIdentity::isStillRunning($worker['pid'], $worker['start']);
    }

    /**
     * Whether the task's job is still queued or reserved by a worker ({@see TaskJobQueue}); null when that
     * cannot be answered, which the caller treats as "leave it alone".
     *
     * @param  null|callable(string): iterable<mixed>  $payloads
     *                                                            overrides the table read, so the check itself is testable
     * @return callable(Task): ?bool
     */
    public static function queueCheck(?callable $payloads = null): callable
    {
        return static fn (Task $task): ?bool => TaskJobQueue::isQueued($task, $payloads);
    }

    /**
     * Whether any serialised queue member is the given job.
     *
     * @param  array<int, mixed>  $members  raw ZSET or list members
     */
    public static function membersCarryJob(array $members, string $jobId): bool
    {
        return TaskJobQueue::membersCarryJob($members, $jobId);
    }

    /**
     * The deploy log this task's username last wrote, when this task wrote it: an older deploy's verdict says
     * nothing of its work. A recorded deploy id is matched as is, since a resumed log started before the task.
     *
     * @return array<string, mixed>|null
     */
    public static function deployLogOf(Task $task): ?array
    {
        if (! $task->isDeploy()) {
            return null;
        }

        $username = $task->username;
        if (! is_string($username) || $username === '') {
            return null;
        }

        $latest = self::readLatestLog($username);
        if (! is_array($latest)) {
            return null;
        }

        $deployId = $task->details['deploy_id'] ?? null;
        if (is_string($deployId) && $deployId !== '') {
            return ($latest['id'] ?? null) === $deployId ? $latest : self::ownVerdict($username, $deployId);
        }

        return self::startedBeforeTheTask($task, $latest) ? null : $latest;
    }

    /**
     * The verdict the task's own deploy log ends with, once a later deploy has taken latest.json over: that deploy could
     * only start after this one freed the lock, so this one is over, and its task settles by its verdict as it would
     * have by latest.json. Null when the log ends without one.
     *
     * @return array<string, mixed>|null
     */
    private static function ownVerdict(string $username, string $deployId): ?array
    {
        try {
            $own = DeployLogger::forDeploy($username, $deployId)->ownStatus();
        } catch (\Throwable $e) {
            Log::warning('Could not read deploy '.$deployId.' of '.$username.': '.$e->getMessage());

            return null;
        }
        $status = $own['status'] ?? null;

        return is_string($status) && $status !== '' && $status !== DeployLogger::STATUS_RUNNING ? $own : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readLatestLog(string $username): ?array
    {
        try {
            return DeployLogger::readLatestFor($username);
        } catch (\Throwable $e) {
            Log::warning('Could not read the deploy log for '.$username.': '.$e->getMessage());

            return null;
        }
    }

    /**
     * A log started well before the task did belongs to an earlier deploy. The minute
     * of slack absorbs clock and ordering jitter.
     *
     * @param  array<string, mixed>  $latest
     */
    private static function startedBeforeTheTask(Task $task, array $latest): bool
    {
        $startedFrom = $latest['started_at'] ?? null;

        return $task->started_at !== null && is_numeric($startedFrom)
            && (int) $startedFrom < $task->started_at->getTimestamp() - 60;
    }
}
