<?php

namespace App\Jobs;

use App\Exceptions\DeployAlreadyRunningException;
use App\Exceptions\ProblemException;
use App\Exceptions\TaskCancelledException;
use App\Jobs\Concerns\AttachTask;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Findings\Finding;
use App\Lib\Project\ApiAccess;
use App\Models\User;
use App\Support\JobBudget;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\ProjectEnvironment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * Re-point a container project's environment at the env_vars it now carries,
 * without a rebuild: rewrite the env files, refresh the generated run file's
 * `environment:` and start the stack, which recreates only the services whose
 * configuration changed. Behind the 202 PUT /projects/{username}/env-vars.
 */
class ApplyEnvVars implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /** How long an apply waits for a deploy or an earlier apply that holds the project's lock. */
    private const WAIT_FOR_LOCK_SECONDS = 600;

    /** The project's warning while its app does not run with the variables last applied. */
    public const NOT_RUNNING = 'env_vars_app_not_running';

    /** The project's row; null on a job queued before it was recorded. */
    public ?int $userId = null;

    /**
     * @param  list<string>  $replaced  the keys the run file was generated with, so the ones
     *                                  the account no longer sets are taken back out of its `environment:`
     */
    public function __construct(
        public string $username,
        public array $replaced = [],
        ?int $userId = null,
    ) {
        $this->userId = $userId;
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $user = $this->project();
            if ($user === null) {
                throw new TaskCancelledException;
            }
            $this->throwIfCancelled();

            $this->apply($user);
        });
    }

    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Apply env vars job failed'));
        }

        (new ApiAccess(app(System::class)))->markPendingFailure($this->username);
    }

    /**
     * By row id once the job carries one: a project deleted and created again
     * under the same name is not the one this was queued for.
     */
    private function project(): ?User
    {
        return $this->userId === null
            ? User::findByUsername($this->username)
            : User::query()->whereKey($this->userId)->first();
    }

    private function apply(User $user): void
    {
        $runtime = $user->project(app(System::class))->runtime();
        if (! $runtime instanceof Dind) {
            throw new RuntimeException("Project '{$this->username}' is not a container project.");
        }

        $lock = $this->lockDeploy($user);

        try {
            if ($this->project() === null) {
                throw new TaskCancelledException;
            }
            $this->restartWithEnvironment($runtime, $user);
        } finally {
            $lock->release();
        }
    }

    private function restartWithEnvironment(Dind $runtime, User $user): void
    {
        $api = new ApiAccess($runtime->system());
        $this->logTaskStep('Writing the environment variables');
        self::refuseWhatComposeWouldReach($runtime);
        $replaced = ProjectEnvironment::keysToReplace($user, $this->replaced);
        $runtime->applyProjectEnvVars();
        $runtime->composeWriter()->mergeAccountEnv($user->getEnvVars(), $replaced);
        $apiEnv = $api->envFor($user);
        $runtime->composeWriter()->mergeApiAccessEnv($apiEnv);

        $this->logTaskStep('Starting the app with them');
        $result = $runtime->projectAction('up');
        if (($result['exit_code'] ?? 1) !== 0) {
            $this->failNotRunning($user, self::composeError($result));
        }

        // compose up returns once the containers are created, not once the app runs: a PATH or PORT it cannot run
        // with leaves it restarting, or listening where nothing routes.
        $notRunning = self::notRunning($runtime);
        if ($notRunning !== null) {
            $this->failNotRunning($user, $notRunning);
        }
        self::takeBackNotRunning($user);

        $api->confirmDelivery($this->username, $apiEnv);
    }

    /**
     * A run file refused whatever the new values are is an older one, which the `up` writes again: it is written before
     * the check, so only what the values themselves reach stops the apply.
     */
    private static function refuseWhatComposeWouldReach(Dind $runtime): void
    {
        $environment = $runtime->environment();
        $refused = $environment->refusedInComposeFiles();
        if ($refused !== [] && $environment->refusedInComposeFilesWithoutAccountVars() !== []) {
            $runtime->refreshRunFile();
            $environment->refuseEscapingComposeFiles();

            return;
        }
        if ($refused !== []) {
            throw new RuntimeException(
                'Not applied: with these values the compose file would reach what hosting does not allow ('
                .implode('; ', $refused).'). Change the value or the compose file; the running app is unchanged.'
            );
        }
    }

    private static function notRunning(Dind $runtime): ?string
    {
        return $runtime->app() === null ? null : $runtime->appHealth()->startFailure();
    }

    /**
     * A deployed project reads as running with errors, as after a deploy that serves with warnings, until an apply it
     * runs with. One never deployed keeps its status: it decides whether the next deploy installs or upgrades.
     */
    private function failNotRunning(User $user, ?string $why): never
    {
        $message = $why === null
            ? 'The application could not be started with the new environment variables.'
            : "The app did not start with the new environment variables: {$why}";
        $user->refresh();
        $warnings = array_values(array_filter(
            Finding::allStored($user->getDeploymentWarnings()),
            static fn (Finding $warning): bool => $warning->code !== self::NOT_RUNNING,
        ));
        $warnings[] = new Finding(self::NOT_RUNNING, $message);
        $details = ['deployment_warnings' => Finding::storable($warnings)];
        if (in_array($user->getDeploymentStatus(), ['success', 'partial'], true)) {
            $details['deployment_status'] = 'partial';
        }
        $user->setDetails($details);
        $user->save();

        throw new RuntimeException($message);
    }

    private static function takeBackNotRunning(User $user): void
    {
        $user->refresh();
        $warnings = Finding::allStored($user->getDeploymentWarnings());
        $kept = array_values(array_filter($warnings, static fn (Finding $warning): bool => $warning->code !== self::NOT_RUNNING));
        if (count($kept) === count($warnings)) {
            return;
        }
        $details = ['deployment_warnings' => Finding::storable($kept)];
        if ($kept === [] && $user->getDeploymentStatus() === 'partial') {
            $details['deployment_status'] = 'success';
        }
        $user->setDetails($details);
        $user->save();
    }

    /**
     * The account lock. Nothing retries a failed apply, so a deploy, backup or earlier apply that holds it is waited
     * for; a delete is not, and neither is a holder in this very process, which would never let go.
     */
    private function lockDeploy(User $user): DeployLock
    {
        $deadline = time() + self::WAIT_FOR_LOCK_SECONDS;
        $waiting = false;
        while (true) {
            try {
                return DeployLock::acquireFor($user->username, DeployLock::HOLDER_ENV_VARS);
            } catch (DeployAlreadyRunningException $e) {
                if (! self::canWaitFor($user->username) || time() >= $deadline) {
                    $this->recordProblem($e->getMessage());

                    throw new RuntimeException($e->getMessage(), 0, $e);
                }
                if (! $waiting) {
                    $this->logTaskStep($e->getMessage().' Waiting for it to finish.');
                    $waiting = true;
                }
                $this->throwIfCancelled();
                sleep(1);
            }
        }
    }

    private static function canWaitFor(string $username): bool
    {
        return ! DeployLock::heldByThisProcess($username)
            && DeployLock::heldBy($username) !== DeployLock::HOLDER_DELETE;
    }

    private function recordProblem(string $message): void
    {
        $task = $this->task();
        if ($task === null) {
            return;
        }

        $problem = ProblemException::one('env_vars', 'deploy_already_running', $message);
        $task->details = array_merge($task->details ?? [], ['problems' => $problem->problems]);
        $task->save();
    }

    /**
     * What compose said on stderr; null when it said nothing.
     *
     * @param  array{stdout?: string, stderr?: string, exit_code?: int}  $result
     */
    private static function composeError(array $result): ?string
    {
        $message = trim((string) ($result['stderr'] ?? ''));

        return $message === '' ? null : $message;
    }
}
