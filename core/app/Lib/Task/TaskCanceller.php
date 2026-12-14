<?php

namespace App\Lib\Task;

use App\Jobs\Concerns\AttachTask;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\ProcessIdentity;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class TaskCanceller
{
    /** @var callable */
    private $isStillRunning;

    /** @var callable */
    private $cancelDeploy;

    /** @var callable */
    private $forgetUncreated;

    /**
     * @param  null|callable(mixed, mixed): bool  $isStillRunning
     * @param  null|callable(Task): void  $cancelDeploy
     * @param  null|callable(Task): void  $forgetUncreated
     */
    public function __construct(private ProcessTreeKiller $killer, mixed $isStillRunning = null, mixed $cancelDeploy = null, mixed $forgetUncreated = null)
    {
        $this->isStillRunning = $isStillRunning ?? [ProcessIdentity::class, 'isStillRunning'];
        $this->cancelDeploy = $cancelDeploy ?? [self::class, 'tearDownHalfStartedApp'];
        $this->forgetUncreated = $forgetUncreated ?? [self::class, 'forgetProjectNeverCreated'];
    }

    /**
     * Marks the task cancelled and stops its process, when it has one. A task the worker finished or took since it
     * was read is answered like a terminal one. A running task nothing can stop whose worker died with the core (a
     * restart, an OOM kill) is retired at once, as the reconciler would a few minutes later, so the project does not
     * stay busy until then.
     *
     * @return array{cancelled: bool, message?: string}
     */
    public function cancel(Task $task): array
    {
        if ($task->isTerminal()) {
            return self::refused('Task cannot be cancelled');
        }

        $wasRunning = $task->status === Task::STATUS_RUNNING;

        if ($wasRunning && (self::cannotBeStopped($task) || ! $this->deployCanBeStopped($task))) {
            if (TaskReconciler::retireIfWorkerGone($task)) {
                return $task->refresh()->status === Task::STATUS_CANCELLED
                    ? ['cancelled' => true]
                    : self::refused("Task cannot be cancelled: it had already finished ({$task->status}).");
            }

            return self::refused('This task is already running and cannot be stopped; wait for it to finish.');
        }

        $cancelled = $wasRunning ? $task->markCancelled() : $this->withdrawQueued($task);
        if (! $cancelled) {
            return self::refused('Task cannot be cancelled');
        }

        $deploy = $this->cancelOwnDeploy($task, $wasRunning);
        $pid = $deploy['pid'] ?? $this->ownPid($task);
        if (is_int($pid) && $pid > 0) {
            $this->killer->kill($pid);
        }

        if ($deploy['cancelled'] ?? false) {
            ($this->cancelDeploy)($task);
        }

        return ['cancelled' => true];
    }

    /**
     * Best-effort teardown of what a cancelled deploy had already started: it
     * never destroys the account, so a failure is only logged.
     */
    private static function tearDownHalfStartedApp(Task $task): void
    {
        try {
            $user = is_string($task->username) ? User::findByUsername($task->username) : null;
            $user?->project()->cancelRunningDeploy();
        } catch (\Throwable $e) {
            Log::warning("Deploy cancel cleanup failed for {$task->username}: {$e->getMessage()}");
        }
    }

    /**
     * Only the create's own job makes the project's account (the home, the Linux user, the account's stack); the row
     * is written when the create is queued. A project is never kept without an account, so a create cancelled before
     * its job ran has its records removed; nothing on the host was made, so nothing there is touched. A failure leaves
     * the project as it was and is only logged: the cancel stands. A create cancelled after its worker took it but
     * before it set anything up goes the same way ({@see DeployProject}).
     */
    public static function forgetProjectNeverCreated(Task $task): void
    {
        try {
            $user = is_string($task->username) ? User::findByUsername($task->username) : null;
            $user?->project()->forgetRecords();
        } catch (\Throwable $e) {
            Log::warning("Removing project {$task->username}, whose create was cancelled before it ran, failed: {$e->getMessage()}");
        }
    }

    /**
     * @return array{cancelled: false, message: string}
     */
    private static function refused(string $message): array
    {
        return [
            'cancelled' => false,
            'message' => $message,
        ];
    }

    /**
     * Nothing can stop a running job without a pid (backup, restore, staging, push):
     * marking it cancelled would hide its real outcome.
     */
    private static function cannotBeStopped(Task $task): bool
    {
        return ! $task->isDeploy() && $task->pid === null;
    }

    /**
     * A running deploy stops only through its own running deploy log (the pipeline polls its cancel flag) or its
     * live pid. A deploy that has neither (a classic project's, which opens no log) runs to the end whatever the
     * row says, and then records `deployment_status: success` on a task answered cancelled.
     */
    private function deployCanBeStopped(Task $task): bool
    {
        if (! $task->isDeploy()) {
            return true;
        }

        $log = TaskReconciler::deployLogOf($task);
        if ($log !== null && ($log['status'] ?? null) === DeployLogger::STATUS_RUNNING) {
            return true;
        }

        return $this->ownPid($task) !== null;
    }

    /**
     * Cancels the deploy this task runs, by its log, and names the pid that log streams, as only that deploy writes
     * `tasks.pid`. Null when it runs none: a queued task, or the latest log is another's or not running.
     *
     * @return ?array{cancelled: bool, pid: ?int}
     */
    private function cancelOwnDeploy(Task $task, bool $wasRunning): ?array
    {
        $log = $wasRunning ? TaskReconciler::deployLogOf($task) : null;
        if ($log === null || ($log['status'] ?? null) !== DeployLogger::STATUS_RUNNING) {
            return null;
        }

        return DeployLogger::requestCancel((string) $task->username);
    }

    /** The task's own pid, while its recorded start time still matches, so a reused pid is never signalled. */
    private function ownPid(Task $task): ?int
    {
        if ($task->pid !== null && ($this->isStillRunning)($task->pid, $task->pid_start_time)) {
            return $task->pid;
        }

        return null;
    }

    /**
     * Cancel a task only while it is still queued: its job then exits before doing anything ({@see AttachTask::runTask()}),
     * so there is no process to stop. False when a worker took it first.
     */
    public function cancelQueued(Task $task): bool
    {
        return $task->cancelIfQueued();
    }

    /**
     * {@see cancelQueued()} for a caller that asked for this task to be cancelled: a project create withdrawn before its
     * job ran also takes the project it queued ({@see forgetProjectNeverCreated()}). A delete cancels the queued work
     * of the project it removes itself, so it uses cancelQueued().
     */
    public function withdrawQueued(Task $task): bool
    {
        if (! $this->cancelQueued($task)) {
            return false;
        }
        if ($task->job_type === DeployProject::class) {
            ($this->forgetUncreated)($task);
        }

        return true;
    }
}
