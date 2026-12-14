<?php

namespace App\Jobs;

use App\Exceptions\NotFoundException;
use App\Exceptions\ProblemException;
use App\Exceptions\TaskCancelledException;
use App\Http\Controllers\User\DeployLogController;
use App\Jobs\Concerns\AttachTask;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployRequest;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Source\GitUrl;
use App\Lib\Project\Create\CreateFollowUp;
use App\Lib\Project\CreateInspection;
use App\Lib\Task\DeployLogTail;
use App\Lib\Task\TaskCanceller;
use App\Lib\Task\TaskLogSink;
use App\Models\Task;
use App\Models\User;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class DeployProject implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /** How long the deploy waits for a delete holding the account's lock to refuse ({@see waitForARefusingDelete()}). */
    private const DELETE_WAIT_SECONDS = 15;

    /** The project's row; null on a job queued before it was recorded. */
    public ?int $userId = null;

    /** What a typed create does after the account's own deploy ({@see CreateFollowUp::toArray()}); null for a flat create. */
    public ?array $followUp = null;

    /**
     * @param  array<string, list<array<string, mixed>>>|null  $stages
     * @param  ?array<string, mixed>  $inspection  what the create's inspection
     *                                             found, written under the log's first line
     * @param  ?array<string, mixed>  $followUp
     */
    public function __construct(
        public string $username,
        public ?array $stages = null,
        public ?string $recipe = null,
        public ?array $inspection = null,
        ?int $userId = null,
        ?array $followUp = null,
    ) {
        $this->userId = $userId;
        $this->followUp = $followUp;
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $user = $this->project();
            $this->bindDeployContext();

            $sink = new TaskLogSink($this->task());
            DeployLogger::streamTo($sink);

            try {
                $logger = $this->startDeployLog($user);
                DeployRequest::recordTask($logger, $this->task());
                $this->stopIfCancelledBeforeSetUp($logger);
                $this->deploy($user, $logger, $sink);

                $user->refresh();
                $this->recordOutcome($user);
            } finally {
                $sink->flush();
                DeployLogger::stopStreaming();
            }
        });
    }

    protected function runDeployment(User $user, ?DeployLogger $logger, callable $keepTail): void
    {
        $user->project()->runDeployment($logger, $keepTail);
    }

    /**
     * By row id once the job carries one: a project deleted and created again
     * under the same name is not the one this deploy was queued for.
     */
    private function project(): User
    {
        if ($this->userId === null) {
            return User::findByUsernameOrFail($this->username);
        }

        return User::query()->whereKey($this->userId)->first()
            ?? throw new NotFoundException("Project '{$this->username}' not found.", User::class);
    }

    /**
     * Set even when null: the worker's singletons outlive the previous job.
     */
    private function bindDeployContext(): void
    {
        app(DeployPlanContext::class)->set($this->stages !== null ? DeployPlan::fromArray($this->stages) : null);
        app(RecipeChoiceContext::class)->set($this->recipe);
    }

    private function startDeployLog(User $user): ?DeployLogger
    {
        if (! $user->hasGitProject() && $user->getTemplate() !== 'dind') {
            return null;
        }

        $this->waitForARefusingDelete($user);
        $logger = DeployLogger::startSafely($user->username);
        if ($logger === null) {
            return null;
        }

        $gitRepo = $user->getGitRepo();
        $logger->info($gitRepo
            ? 'Deploy started (source: git, repo: '.GitUrl::sanitize($gitRepo).')'
            : 'Deploy started (source: dind template)');
        CreateInspection::fromArray($this->inspection)?->writeTo($logger);

        return $logger;
    }

    /**
     * A cancel that came after the worker took the task, while it waited for its log, lands on the task alone
     * ({@see DeployLogController::cancel()}). Nothing is set up yet, so the create
     * stops as one withdrawn from the queue does. Checked once the log is open: a cancel from then on finds the log
     * running and stops the deploy by it.
     *
     * @throws TaskCancelledException
     */
    private function stopIfCancelledBeforeSetUp(?DeployLogger $logger): void
    {
        $task = $this->task();
        if ($task === null || ! $this->isCancelled()) {
            return;
        }

        $logger?->info('Deploy cancelled before it started');
        $logger?->finish(DeployLogger::STATUS_CANCELLED);
        $this->forgetProjectNeverSetUp($task);

        throw new TaskCancelledException;
    }

    protected function forgetProjectNeverSetUp(Task $task): void
    {
        TaskCanceller::forgetProjectNeverCreated($task);
    }

    /**
     * A delete that took the account's lock first is refused once it sees this task running. Failing on its
     * lock at once would fail both and leave an active project with no container, so the deploy waits, and
     * stops as cancelled if the project went after all. A delete still holding the lock after the wait fails
     * the deploy.
     *
     * @throws TaskCancelledException
     */
    private function waitForARefusingDelete(User $user): void
    {
        DeployLock::waitWhileDeleting($user->username, self::DELETE_WAIT_SECONDS, fn () => $this->pauseForDelete());
        if (! User::query()->whereKey($user->getKey())->exists()) {
            throw new TaskCancelledException;
        }
    }

    /** One step of {@see waitForARefusingDelete()}. */
    protected function pauseForDelete(): void
    {
        usleep(200_000);
    }

    /**
     * A failed pipeline has already rolled the account back and deleted the
     * deploy log, so the log's tail is kept on the task and only the message is raised.
     */
    private function deploy(User $user, ?DeployLogger $logger, TaskLogSink $sink): void
    {
        $tailKept = false;
        $keepTail = function (DeployLogger $failed) use ($sink, &$tailKept): void {
            $sink->flush();
            $tailKept = DeployLogTail::preserve($this->task(), $failed);
        };

        try {
            $this->runDeployment($user, $logger, $keepTail);
            CreateFollowUp::fromArray($this->followUp)?->run($user->refresh(), $logger, fn (string $line) => $this->logTask($line));
        } catch (ValidationException $e) {
            if ($this->isCancellation($e)) {
                throw new TaskCancelledException;
            }

            $summary = $this->validationSummary($e);
            throw new RuntimeException($tailKept ? DeployLogTail::retarget($summary) : $summary, 0, $e);
        }
    }

    /**
     * A cancel is an expected outcome: no failed job, no ERROR line.
     */
    private function isCancellation(ValidationException $e): bool
    {
        return $e instanceof ProblemException && ($e->problems[0]['code'] ?? null) === 'deploy_cancelled';
    }

    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Deploy job failed'));
        }
    }

    private function recordOutcome(User $user): void
    {
        $task = $this->task();
        if ($task === null) {
            return;
        }

        $details = $task->details ?? [];
        $status = $user->getDeploymentStatus();

        if ($status === 'partial') {
            $details['deployment_status'] = 'partial';
            $warnings = $user->getDeploymentWarnings();
            if ($warnings !== []) {
                $details['deployment_warnings'] = $warnings;
            }
        } elseif ($this->stoppedBeforeFilesArrived($user, $status)) {
            $details['waiting_for_files'] = true;
        } else {
            $details['deployment_status'] = $status === 'unknown' ? 'success' : $status;
        }

        $task->details = $details;
        $task->save();
    }

    /**
     * The zip/placeholder path: the pipeline stops after preparing and waits for an upload.
     */
    private function stoppedBeforeFilesArrived(User $user, string $status): bool
    {
        return $user->getTemplate() === 'dind' && ! $user->hasGitProject() && $status === 'unknown';
    }

    private function validationSummary(ValidationException $e): string
    {
        $messages = $e->errors();
        $flat = [];
        foreach ($messages as $fieldMessages) {
            foreach ($fieldMessages as $message) {
                $flat[] = $message;
            }
        }

        return $flat !== [] ? implode(' | ', $flat) : $e->getMessage();
    }
}
