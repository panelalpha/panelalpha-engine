<?php

namespace App\Jobs;

use App\Exceptions\DeployAlreadyRunningException;
use App\Exceptions\ProblemException;
use App\Exceptions\TaskCancelledException;
use App\Jobs\Concerns\AttachTask;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployRequest;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Source\ArchiveImportMode;
use App\Lib\Project\ArchiveDrop;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Task\TaskLogSink;
use App\Lib\Upload\ArchiveSource;
use App\Models\User;
use App\Rules\RuleExpectation;
use App\Support\JobBudget;
use App\System;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * A rebuild or an archive deploy of a project that exists, or a git pull,
 * branch change or revert of its Deploy-managed checkout and the rebuild
 * after it: behind the 202 POST /projects/{username}/rebuild, /deploy-archive
 * and the three /git endpoints answer with.
 */
class RebuildProject implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /** How long a deploy waits for a PHP webserver switch that is running when it starts. */
    private const WEBSERVER_SWITCH_WAIT_SECONDS = 900;

    private const WEBSERVER_SWITCH_POLL_SECONDS = 5;

    /** The project's row; null on a job queued before it was recorded. */
    public ?int $userId = null;

    /** The archive at zipPath was put into the project for this deploy alone (by the CLI), and goes once it has ended. */
    public bool $ownsArchive = false;

    /** An archive deploy's upload or URL ({@see ArchiveSource::toArray()}); null for a path or no archive. */
    public ?array $archive = null;

    /** How the archive is written into ~/project ({@see ArchiveImportMode}); null replaces it, as a job queued before the choice did. */
    public ?string $archiveMode = null;

    /**
     * @param  array<string, list<array<string, mixed>>>|null  $stages
     * @param  array<string, string>|null  $git  a git action's input: `path` and `strategy`, `branch` or `ref`
     */
    public function __construct(
        public string $username,
        public string $action = ProjectRebuild::REBUILD,
        public ?string $zipPath = null,
        public ?array $stages = null,
        public ?string $recipe = null,
        public ?array $git = null,
        ?int $userId = null,
        bool $ownsArchive = false,
        ?array $archive = null,
        ?string $archiveMode = null,
    ) {
        $this->userId = $userId;
        $this->ownsArchive = $ownsArchive;
        $this->archive = $archive;
        $this->archiveMode = $archiveMode;
        $this->onQueue('default');
    }

    /** The archive this deploy owns goes however it ended, cancelled before it began included. */
    public function handle(ProjectRebuild $rebuild): void
    {
        try {
            $this->runTask(function () use ($rebuild): void {
                $user = $this->project();
                if ($user === null) {
                    $this->logTask("Not deploying: project '{$this->username}' was deleted.");
                    throw new TaskCancelledException;
                }

                $this->bindDeployContext();
                $result = $this->rebuild($rebuild, $user);

                $user->refresh();
                $this->recordOutcome($user, $result);
            });
        } finally {
            $this->removeOwnArchive();
        }
    }

    /** An API caller's zip_path is theirs, and stays where they put it. */
    private function removeOwnArchive(): void
    {
        $user = $this->ownsArchive && $this->zipPath !== null ? $this->project() : null;
        if ($user !== null) {
            app(ArchiveDrop::class)->discard($user, (string) $this->zipPath);
        }
    }

    /**
     * Set even when null: the worker's singletons outlive the previous job.
     */
    private function bindDeployContext(): void
    {
        app(DeployPlanContext::class)->set($this->stages !== null ? DeployPlan::fromArray($this->stages) : null);
        app(RecipeChoiceContext::class)->set($this->recipe);
    }

    /**
     * Runs the rebuild with its log streamed onto the task. A task cancelled while
     * queued stops before touching the deploy log, and a deploy started without a
     * task (the CLI, a push) may have taken the lock since this one was queued.
     *
     * @return array<string, mixed>
     */
    private function rebuild(ProjectRebuild $rebuild, User $user): array
    {
        $sink = new TaskLogSink($this->task());
        DeployLogger::streamTo($sink);

        try {
            $this->throwIfCancelled();
            if ($this->waitForWebserverSwitch()) {
                // The switch rebuilt the project meanwhile and saved what it wrote.
                $user->refresh();
            }
            $logger = $rebuild->openLog($user, $this->action);
            DeployRequest::recordTask($logger, $this->task());

            return $rebuild->run(
                $user, $this->action, $logger, $this->zipPath, $this->git ?? [], ArchiveSource::fromArray($this->archive),
                ArchiveImportMode::orReplace($this->archiveMode),
            );
        } catch (DeployAlreadyRunningException $e) {
            throw $this->failure(ProblemException::one('deploy', 'deploy_already_running', $e->getMessage()));
        } catch (ValidationException $e) {
            throw $this->failure($e);
        } finally {
            $sink->flush();
            DeployLogger::stopStreaming();
        }
    }

    /**
     * A PHP webserver switch moves the host-state link first and rebuilds every project after it. A deploy run beside it
     * built for a webserver whose configuration was not written yet, and its host-wide render sent every PHP site to an
     * upstream that did not answer yet. So a deploy queued just before a switch waits for it to end, before it takes the
     * deploy lock the switch itself waits for, and then runs on the new webserver.
     *
     * @return bool whether it waited
     *
     * @throws ProblemException 409 webserver_switching when the switch outlasts the wait
     */
    private function waitForWebserverSwitch(): bool
    {
        $waited = 0;
        while ($this->webserverSwitchRunning()) {
            if ($waited === 0) {
                $this->logTask('Waiting for the PHP webserver switch to finish before deploying.');
            }
            if ($waited >= self::WEBSERVER_SWITCH_WAIT_SECONDS) {
                throw ProblemException::conflict(
                    'webserver',
                    'webserver_switching',
                    "The PHP webserver was still being switched after {$waited} s; deploy again once the switch has finished.",
                );
            }
            $this->throwIfCancelled();
            $this->pauseForWebserverSwitch(self::WEBSERVER_SWITCH_POLL_SECONDS);
            $waited += self::WEBSERVER_SWITCH_POLL_SECONDS;
        }

        return $waited > 0;
    }

    protected function webserverSwitchRunning(): bool
    {
        return app(System::class)->isChangeWebserverScriptRunning();
    }

    protected function pauseForWebserverSwitch(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * By row id once the job carries one: a project deleted and created again
     * under the same name is not the one this rebuild was queued for.
     */
    private function project(): ?User
    {
        return $this->userId === null
            ? User::findByUsername($this->username)
            : User::query()->whereKey($this->userId)->first();
    }

    /** Also what runs for a job that never reached the end of handle(), a timed-out one. */
    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Rebuild job failed'));
        }
        $this->removeOwnArchive();
    }

    /**
     * The failure on the task in the 422's shape: `problems` with the
     * code, stage and deploy log offset, and the message as `details.error`.
     */
    private function failure(ValidationException $e): Throwable
    {
        $problems = $e instanceof ProblemException && $e->problems !== []
            ? $e->problems
            : RuleExpectation::problems($e->validator);

        $task = $this->task();
        if ($task !== null && $problems !== []) {
            $task->details = array_merge($task->details ?? [], ['problems' => $problems]);
            $task->save();
        }

        if (($problems[0]['code'] ?? null) === 'deploy_cancelled') {
            return new TaskCancelledException;
        }

        $messages = array_merge(...array_values($e->errors()));

        return new RuntimeException($messages !== [] ? implode(' | ', $messages) : $e->getMessage(), 0, $e);
    }

    /**
     * @param  array<string, mixed>  $result  what the run reported, e.g. the commit a git action left
     */
    private function recordOutcome(User $user, array $result): void
    {
        $task = $this->task();
        if ($task === null) {
            return;
        }

        $details = array_merge($task->details ?? [], $result);
        $status = $user->getDeploymentStatus();
        if ($status === 'partial') {
            $details['deployment_status'] = 'partial';
            $warnings = $user->getDeploymentWarnings();
            if ($warnings !== []) {
                $details['deployment_warnings'] = $warnings;
            }
        } else {
            $details['deployment_status'] = $status === 'unknown' ? 'success' : $status;
        }

        $task->details = $details;
        $task->save();
    }
}
