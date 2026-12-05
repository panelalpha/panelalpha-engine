<?php

namespace App\Jobs\Concerns;

use App\Exceptions\TaskCancelledException;
use App\Jobs\Middleware\RecordCoverage;
use App\Lib\Deploy\DeployLog\ProcessIdentity;
use App\Lib\Task\FailureCode;
use App\Lib\Task\TaskPruner;
use App\Lib\Task\TaskReconciler;
use App\Lib\Task\TaskStep;
use App\Models\Task;
use App\Models\TaskLog;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

trait AttachTask
{
    public ?int $taskId = null;

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RecordCoverage];
    }

    public function attachTask(Task $task): static
    {
        if ($this->taskId !== null) {
            throw new LogicException('Task already attached');
        }

        $this->taskId = $task->id;

        if (is_string($this->queue) && $this->queue !== '') {
            $task->queue = $this->queue;
            $task->save();
        }

        return $this;
    }

    public function task(): ?Task
    {
        if ($this->taskId === null) {
            return null;
        }

        return Task::find($this->taskId);
    }

    public function markRunning(): void
    {
        $task = $this->task();
        if ($task === null) {
            return;
        }

        // The payload uuid, not getJobId(): a database job's id is its row id.
        $jobId = null;
        if (isset($this->job) && is_object($this->job) && method_exists($this->job, 'uuid')) {
            $jobId = $this->job->uuid();
        }
        // Recorded by the write that takes the task: one taken never lacks it,
        // and one cancelled after this copy was read is neither taken nor written.
        $task->markRunning(is_string($jobId) ? $jobId : null, $this->worker());
    }

    /**
     * The worker process running this task. Its queue row stays reserved for a
     * day after the worker dies, so the reconciler asks whether this process
     * is still alive instead ({@see TaskReconciler::workerGone()}).
     *
     * @return array<string, mixed>
     */
    private function worker(): array
    {
        $pid = getmypid();
        $start = is_int($pid) ? ProcessIdentity::startTime($pid) : null;

        return $start === null ? [] : [Task::WORKER => ['pid' => $pid, 'start' => $start]];
    }

    public function markCompleted(): void
    {
        $this->task()?->markCompleted();
    }

    public function markFailed(Throwable $e): void
    {
        $this->task()?->markFailed($e->getMessage(), FailureCode::of($e), FailureCode::facts($e));
    }

    public function markCancelled(): void
    {
        $this->task()?->markCancelled();
    }

    public function setTaskPid(?int $pid): void
    {
        $task = $this->task();
        if ($task === null) {
            return;
        }

        $startTime = $pid === null ? null : ProcessIdentity::startTime($pid);
        $task->setPid($pid, $startTime);
    }

    /** Whether this job writes step lines, so a failure ends its log with the error. */
    private bool $logsSteps = false;

    /**
     * A step line the task log shows as a deploy's ({@see TaskStep}): what the job is doing now, a size, a warning.
     */
    public function logTaskStep(string $message, string $level = 'info', ?string $stage = null): void
    {
        $task = $this->task();
        if ($task === null || $message === '') {
            return;
        }
        $this->logsSteps = true;

        TaskLog::create([
            'task_id' => $task->id,
            'log' => TaskStep::payload($message, $level, $stage),
        ]);
    }

    public function logTask(string $log): void
    {
        $task = $this->task();
        if ($task === null || $log === '') {
            return;
        }

        TaskLog::create([
            'task_id' => $task->id,
            'log' => $log,
        ]);
    }

    public function isCancelled(): bool
    {
        $task = $this->task();

        return $task !== null && $task->status === Task::STATUS_CANCELLED;
    }

    public function throwIfCancelled(): void
    {
        if ($this->isCancelled()) {
            throw new TaskCancelledException;
        }
    }

    public function runTask(callable $work): mixed
    {
        $task = $this->task();
        if ($task === null) {
            return $work();
        }

        $this->markRunning();
        if ($this->isCancelled()) {
            $this->cancelledBeforeWork();

            return null;
        }

        try {
            $result = $work();
            $this->markCompleted();

            return $result;
        } catch (TaskCancelledException $e) {
            $this->markCancelled();

            return null;
        } catch (Throwable $e) {
            if ($this->logsSteps) {
                $this->logTaskStep('Failed: '.$e->getMessage(), 'error');
            }
            $this->markFailed($e);
            throw $e;
        } finally {
            $this->trimAttachedTaskLogs();
        }
    }

    /**
     * Releases what was reserved for this job when it was queued, once its task
     * turns out cancelled before the work began. Nothing by default.
     */
    protected function cancelledBeforeWork(): void {}

    private function trimAttachedTaskLogs(): void
    {
        try {
            $task = $this->task();
            if ($task === null) {
                return;
            }
            $task->refresh();
            TaskPruner::trimTask($task);
        } catch (Throwable $e) {
            Log::warning('Task log trim failed: '.$e->getMessage());
        }
    }
}
