<?php

namespace Tests\Integration\Deploy;

use App\Jobs\ApplyEnvVars;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Project\ApiAccess;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\ProjectEnvironment;
use App\System\Project\Dind\AbstractApplication;
use App\System\Project\Dind\AppHealth;
use App\System\Project\Dind\ComposeWriter;
use App\System\Project\Runtime;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\NewAccessToken;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingSystem;
use Tests\TestCase;

/**
 * The queued env var apply: rewrite the env files, refresh the run file's
 * `environment:` and start the stack, with no rebuild.
 */
class ApplyEnvVarsJobTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_it_rewrites_the_env_and_starts_the_stack(): void
    {
        $user = $this->dindUser(['FOO' => 'bar']);
        $runtime = $this->runtimeExpecting(['FOO' => 'bar'], ['OLD'], 0);

        $task = $this->runJob($user, $runtime, ['OLD']);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
    }

    /**
     * Keys removed with `apply: none` are no longer stored, so the request that applies later names none of them; the
     * run file still sets what the last apply wrote there, and those are taken out.
     */
    public function test_keys_the_last_apply_set_are_taken_out_though_the_request_no_longer_names_them(): void
    {
        $user = $this->dindUser([]);
        $user->setDetails(['env_service_keys' => ['APP_ENV', 'SECRET_TOKEN']]);
        $user->save();
        $runtime = $this->runtimeExpecting([], ['APP_ENV', 'SECRET_TOKEN'], 0);

        $task = $this->runJob($user, $runtime, []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
    }

    public function test_a_failed_compose_up_fails_the_task(): void
    {
        $user = $this->dindUser(['FOO' => 'bar']);
        $runtime = $this->runtimeExpecting(['FOO' => 'bar'], ['OLD'], 1);

        $task = $this->runJob($user, $runtime, ['OLD'], 'compose up boom');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
    }

    public function test_values_that_make_the_compose_file_reach_a_refused_path_are_not_applied(): void
    {
        $user = $this->deployedDindUser(['ESCAPE_DIR' => '/var/run']);
        $environment = Mockery::mock(ProjectEnvironment::class);
        $environment->shouldReceive('refusedInComposeFiles')->once()->andReturn(['app: ${ESCAPE_DIR:-./safe}:/srv/escape']);
        $environment->shouldReceive('refusedInComposeFilesWithoutAccountVars')->andReturn([]);
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn($environment);
        $runtime->shouldReceive('system')->andReturn(new RecordingSystem);
        $runtime->shouldNotReceive('applyProjectEnvVars', 'composeWriter', 'projectAction');

        $task = $this->runJob($user, $runtime, [], 'Not applied: with these values the compose file would reach what hosting does not allow (app: ${ESCAPE_DIR:-./safe}:/srv/escape)');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame('success', $user->refresh()->getDeploymentStatus());
    }

    /** A project last deployed by an earlier engine: its run file holds what a deploy now takes out. */
    public function test_a_run_file_refused_whatever_the_values_are_is_written_again_before_the_check(): void
    {
        $user = $this->deployedDindUser(['FOO' => 'one']);
        $environment = Mockery::mock(ProjectEnvironment::class);
        $environment->shouldReceive('refusedInComposeFiles')->andReturn(['app: volume /srv:/srv']);
        $environment->shouldReceive('refusedInComposeFilesWithoutAccountVars')->andReturn(['app: volume /srv:/srv']);
        $written = false;
        $environment->shouldReceive('refuseEscapingComposeFiles')->once()->andReturnUsing(function () use (&$written): void {
            $this->assertTrue($written);
        });
        $runtime = $this->runtimeExpecting(['FOO' => 'one'], [], 0, null, $environment);
        $runtime->shouldReceive('refreshRunFile')->once()->andReturnUsing(static function () use (&$written): void {
            $written = true;
        });

        $task = $this->runJob($user, $runtime, []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
    }

    public function test_an_older_run_file_nothing_writes_again_says_to_redeploy(): void
    {
        $user = $this->deployedDindUser(['FOO' => 'one']);
        $environment = Mockery::mock(ProjectEnvironment::class);
        $environment->shouldReceive('refusedInComposeFiles', 'refusedInComposeFilesWithoutAccountVars')->andReturn(['app: volume /srv:/srv']);
        $environment->shouldReceive('refuseEscapingComposeFiles')->andThrow(new \RuntimeException('Not started: redeploy'));
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn($environment);
        $runtime->shouldReceive('system')->andReturn(new RecordingSystem);
        $runtime->shouldReceive('refreshRunFile')->once();
        $runtime->shouldNotReceive('applyProjectEnvVars', 'composeWriter', 'projectAction');

        $task = $this->runJob($user, $runtime, [], 'Not started: redeploy');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
    }

    /** A PATH or PORT the app cannot run with: compose starts the container and nothing serves. */
    public function test_an_app_that_does_not_run_with_the_new_variables_fails_the_task_and_marks_the_project(): void
    {
        $user = $this->deployedDindUser(['PORT' => '9999']);
        $runtime = $this->runtimeExpecting(['PORT' => '9999'], [], 0, 'The application is restarting, not running. It exits with code 127.');

        $task = $this->runJob($user, $runtime, [], 'did not start with the new environment variables');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertStringContainsString('It exits with code 127.', (string) ($task->details['error'] ?? ''));
        $this->assertNotEmpty(preg_grep('/It exits with code 127\./', self::taskLogLines($task)), 'the task log says why');
        $this->assertSame('partial', $user->refresh()->getDeploymentStatus());
        $this->assertSame(['env_vars_app_not_running'], self::warningCodes($user));
    }

    public function test_a_failed_compose_up_says_why_in_the_task_log_and_marks_the_project(): void
    {
        $user = $this->deployedDindUser(['PATH' => '/nowhere']);
        $runtime = $this->runtimeExpecting(['PATH' => '/nowhere'], [], 1);

        $task = $this->runJob($user, $runtime, [], 'compose up boom');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertNotEmpty(preg_grep('/compose up boom/', self::taskLogLines($task)), 'the task log says why');
        $this->assertSame('partial', $user->refresh()->getDeploymentStatus());
        $this->assertSame(['env_vars_app_not_running'], self::warningCodes($user));
    }

    /** Whether the next deploy installs or upgrades reads the status, so a project never deployed keeps its own. */
    public function test_an_apply_on_a_project_never_deployed_keeps_its_status(): void
    {
        $user = $this->dindUser(['PATH' => '/nowhere']);
        $user->setDetails(['deployment_status' => 'failed']);
        $user->save();

        $task = $this->runJob($user, $this->runtimeExpecting(['PATH' => '/nowhere'], [], 1), [], 'compose up boom');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame('failed', $user->refresh()->getDeploymentStatus());
        $this->assertSame(['env_vars_app_not_running'], self::warningCodes($user));
    }

    public function test_an_apply_the_app_runs_with_takes_back_the_warning_an_earlier_one_left(): void
    {
        $user = $this->dindUser([]);
        $user->setDetails(['deployment_status' => 'partial', 'deployment_warnings' => [
            ['code' => 'env_vars_app_not_running', 'message' => 'The app did not start with the new environment variables.'],
        ]]);
        $user->save();

        $task = $this->runJob($user, $this->runtimeExpecting([], [], 0, null), []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertSame('success', $user->refresh()->getDeploymentStatus());
        $this->assertSame([], self::warningCodes($user));
    }

    public function test_an_apply_the_app_runs_with_keeps_the_warnings_of_the_deploy(): void
    {
        $user = $this->dindUser([]);
        $user->setDetails(['deployment_status' => 'partial', 'deployment_warnings' => [
            ['code' => 'app_not_answering', 'message' => 'The application does not answer.'],
            ['code' => 'env_vars_app_not_running', 'message' => 'The app did not start with the new environment variables.'],
        ]]);
        $user->save();

        $task = $this->runJob($user, $this->runtimeExpecting([], [], 0, null), []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertSame('partial', $user->refresh()->getDeploymentStatus());
        $this->assertSame(['app_not_answering'], self::warningCodes($user));
    }

    public function test_it_holds_the_deploy_lock_while_it_applies(): void
    {
        $user = $this->dindUser(['FOO' => 'bar']);

        $writer = Mockery::mock(ComposeWriter::class);
        $writer->shouldReceive('mergeAccountEnv')->once()->with(['FOO' => 'bar'], []);
        $writer->shouldReceive('mergeApiAccessEnv')->once()->andReturn(false);

        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn(Mockery::mock(ProjectEnvironment::class, ['refusedInComposeFiles' => []]));
        $runtime->shouldReceive('applyProjectEnvVars')->once()->andReturnUsing(function () use ($user): void {
            $this->assertSame(DeployLock::HOLDER_ENV_VARS, DeployLock::heldBy($user->username));
        });
        $runtime->shouldReceive('composeWriter')->twice()->andReturn($writer);
        $runtime->shouldReceive('system')->andReturn(new RecordingSystem);
        $runtime->shouldReceive('projectAction')->once()->with('up')->andReturn([
            'stdout' => '',
            'stderr' => '',
            'exit_code' => 0,
        ]);
        $runtime->shouldReceive('app')->andReturn(null);

        $task = $this->runJob($user, $runtime, []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertNull(DeployLock::heldBy($user->username), 'the lock is released');
    }

    /**
     * A rotation hands the new token to the application first and removes the
     * old one only once the stack is up on it.
     */
    public function test_the_token_this_apply_replaces_is_gone_once_the_stack_is_up(): void
    {
        $user = $this->dindUser([]);
        $replaced = $this->mintedToken($user);
        $this->allowance($user, $this->mintedToken($user), $replaced);

        $task = $this->runJob($user, $this->runtimeExpecting([], [], 0), []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertGone($replaced);
    }

    /** A failed apply leaves both tokens valid, and the task says what happened. */
    public function test_the_replaced_token_survives_a_failed_apply(): void
    {
        $user = $this->dindUser([]);
        $replaced = $this->mintedToken($user);
        $current = $this->mintedToken($user);
        $this->allowance($user, $current, $replaced);

        $task = $this->runJob($user, $this->runtimeExpecting([], [], 1), [], 'compose up boom');

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertNull($this->refreshed($replaced)->revoked_at);
        $this->assertNull($this->refreshed($current)->revoked_at);
    }

    /**
     * The apply that succeeds also removes a token no entry tracks, and clears the record.
     */
    public function test_a_successful_apply_removes_the_token_an_earlier_failure_left_tracked(): void
    {
        $user = $this->dindUser([]);
        $left = $this->mintedToken($user);
        $untracked = $this->mintedToken($user);
        $current = $this->mintedToken($user);
        $this->allowance($user, $current, $left);

        $task = $this->runJob($user, $this->runtimeExpecting([], [], 0), []);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertGone($left, 'the tracked token is removed');
        $this->assertGone($untracked, 'and so is the one no entry tracked');
        $this->assertNull($this->refreshed($current)->revoked_at, 'the token handed over stays');
        $this->assertNull((new ApiAccess(new RecordingSystem))->entryFor($user)['pending_revoke_token_id'], 'and nothing is left tracked');
    }

    /**
     * A job serialised with the token it replaced still runs and removes that token by what it delivers.
     */
    public function test_a_job_queued_with_the_token_it_replaced_still_runs(): void
    {
        $user = $this->dindUser([]);
        $replaced = $this->mintedToken($user);
        $current = $this->mintedToken($user);
        $this->allowance($user, $current, $replaced);
        $this->bindRuntime($user, $this->runtimeExpecting([], [], 0));
        $task = Task::start(jobType: ApplyEnvVars::class, queue: 'default', username: $user->username, details: ['action' => ApiAccess::TASK_ACTION]);
        $values = (new ApplyEnvVars($user->username, [], (int) $user->getKey()))->attachTask($task)->__serialize()
            + ['revokeTokenId' => (int) $replaced->accessToken->getKey()];

        $job = unserialize('O:'.strlen(ApplyEnvVars::class).':"'.ApplyEnvVars::class.'"'.substr(serialize($values), 1));
        $this->assertInstanceOf(ApplyEnvVars::class, $job);
        $job->handle();

        $this->assertSame(Task::STATUS_COMPLETED, $task->refresh()->status);
        $this->assertGone($replaced);
        $this->assertNull($this->refreshed($current)->revoked_at);
    }

    private function mintedToken(User $user): NewAccessToken
    {
        return Admin::rootAccount()->createToken('api-access:'.$user->username, ['api']);
    }

    private function assertGone(NewAccessToken $token, string $message = 'the token is no longer on the list'): void
    {
        $this->assertNull(PersonalAccessToken::query()->find($token->accessToken->getKey()), $message);
    }

    private function refreshed(NewAccessToken $token): PersonalAccessToken
    {
        $model = PersonalAccessToken::query()->findOrFail($token->accessToken->getKey());
        $this->assertInstanceOf(PersonalAccessToken::class, $model);

        return $model;
    }

    /** The project's allowance, with $current the token in force and $pending the one it replaced. */
    private function allowance(User $user, NewAccessToken $current, ?NewAccessToken $pending = null): void
    {
        Setting::set(ApiAccess::SETTING, (string) json_encode([[
            'project' => $user->username,
            'scope' => ApiAccess::SCOPE_SELF,
            'mcp' => false,
            'token_id' => (int) $current->accessToken->getKey(),
            'token' => Crypt::encryptString($current->plainTextToken),
            'allowed_at' => now()->toIso8601String(),
            'pending_revoke_token_id' => $pending?->accessToken->getKey(),
        ]]));
    }

    public function test_it_fails_when_the_deploy_lock_is_held(): void
    {
        $user = $this->dindUser(['FOO' => 'bar']);

        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn(Mockery::mock(ProjectEnvironment::class, ['refusedInComposeFiles' => []]));
        $runtime->shouldNotReceive('applyProjectEnvVars');

        $lock = DeployLock::acquireFor($user->username, DeployLock::HOLDER_DELETE);
        try {
            $task = $this->runJob($user, $runtime, [], 'already running');
        } finally {
            $lock->release();
        }

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame('deploy_already_running', $task->details['problems'][0]['code'] ?? null);
    }

    /** A rotate right after an allow: its apply waits for the allow's, then delivers the newest token. */
    public function test_it_waits_for_an_earlier_apply_of_the_same_project_and_then_applies(): void
    {
        $user = $this->dindUser(['FOO' => 'bar']);
        $runtime = $this->runtimeExpecting(['FOO' => 'bar'], [], 0);
        $earlier = $this->holdLockElsewhere($user->username, DeployLock::HOLDER_ENV_VARS, 2);

        try {
            $task = $this->runJob($user, $runtime, []);
        } finally {
            $earlier->stop();
        }

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertFalse($earlier->isRunning());
    }

    /** An allow or rotate during a deploy: the apply waits for the deploy and then hands the token over. */
    public function test_an_apply_queued_behind_a_running_deploy_waits_for_it_and_delivers_the_token(): void
    {
        $user = $this->dindUser([]);
        $token = $this->mintedToken($user);
        $this->allowance($user, $token);
        $delivered = [];
        $writer = Mockery::mock(ComposeWriter::class);
        $writer->shouldReceive('mergeAccountEnv')->once();
        $writer->shouldReceive('mergeApiAccessEnv')->once()->andReturnUsing(function (array $env) use (&$delivered): bool {
            $delivered = $env;

            return true;
        });
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn(Mockery::mock(ProjectEnvironment::class, ['refusedInComposeFiles' => []]));
        $runtime->shouldReceive('applyProjectEnvVars')->once();
        $runtime->shouldReceive('composeWriter')->andReturn($writer);
        $runtime->shouldReceive('system')->andReturn(new RecordingSystem);
        $runtime->shouldReceive('projectAction')->once()->with('up')->andReturn(['stdout' => '', 'stderr' => '', 'exit_code' => 0]);
        $runtime->shouldReceive('app')->andReturn(null);
        $deploy = $this->holdLockElsewhere($user->username, '', 2);

        try {
            $task = $this->runJob($user, $runtime, []);
        } finally {
            $deploy->stop();
        }

        $this->assertSame(Task::STATUS_COMPLETED, $task->status, (string) ($task->details['error'] ?? ''));
        $this->assertSame($token->plainTextToken, $delivered[ApiAccess::ENV_TOKEN] ?? null);
        $this->assertNull(DeployLock::heldBy($user->username), 'the lock is released');
    }

    public function test_an_apply_does_not_wait_for_a_delete(): void
    {
        $user = $this->dindUser([]);
        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn(Mockery::mock(ProjectEnvironment::class, ['refusedInComposeFiles' => []]));
        $runtime->shouldNotReceive('applyProjectEnvVars');
        $delete = $this->holdLockElsewhere($user->username, DeployLock::HOLDER_DELETE, 10);
        $started = microtime(true);

        try {
            $task = $this->runJob($user, $runtime, [], 'is already running');
        } catch (\Throwable $e) {
            $task = null;
        } finally {
            $delete->stop();
        }

        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertNotNull($task);
        $this->assertSame(Task::STATUS_FAILED, $task->status);
    }

    /** The account lock held by another process for $seconds, as a running apply or deploy holds it. */
    private function holdLockElsewhere(string $username, string $holder, int $seconds): Process
    {
        $path = (new DeployLogPaths($username))->lock();
        $ready = $path.'.held';
        $process = new Process([PHP_BINARY, '-r', '@mkdir(dirname($argv[1]), 0777, true); $h = fopen($argv[1], "c"); flock($h, LOCK_EX); ftruncate($h, 0); '
            .'fwrite($h, $argv[2]); fflush($h); touch($argv[3]); sleep((int) $argv[4]);', $path, $holder, $ready, (string) $seconds]);
        $process->start();
        $deadline = microtime(true) + 10;
        while (! is_file($ready) && microtime(true) < $deadline) {
            usleep(20000);
        }
        @unlink($ready);

        return $process;
    }

    /** @param  array<string, string>  $envVars */
    private function deployedDindUser(array $envVars): User
    {
        $user = $this->dindUser($envVars);
        $user->setDetails(['deployment_status' => 'success', 'deployed_before' => true]);
        $user->save();

        return $user;
    }

    /**
     * @param  array<string, string>  $details
     */
    private function dindUser(array $envVars): User
    {
        return $this->makeUser('ap'.bin2hex(random_bytes(4)), [
            'template' => 'dind',
            'env_vars' => $envVars,
        ]);
    }

    private function runJob(User $user, Dind $runtime, array $replaced, ?string $expectedError = null): Task
    {
        $this->bindRuntime($user, $runtime);

        $task = Task::start(jobType: ApplyEnvVars::class, queue: 'default', username: $user->username, details: [
            'action' => 'env_apply',
            'keys' => array_keys($user->getEnvVars()),
        ]);
        $job = (new ApplyEnvVars($user->username, $replaced, (int) $user->getKey()))->attachTask($task);

        try {
            $job->handle();
        } catch (RuntimeException $e) {
            $this->assertNotNull($expectedError, 'unexpected job failure: '.$e->getMessage());
            $this->assertStringContainsString($expectedError, $e->getMessage());
        }

        return $task->refresh();
    }

    /**
     * @param  array<string, string>  $vars
     * @param  list<string>  $replaced
     * @param  ?string  $notRunning  why the started app does not run, as the health check says it; null for no app to check
     */
    private function runtimeExpecting(array $vars, array $replaced, int $exitCode, ?string $notRunning = null, ?ProjectEnvironment $environment = null): Dind
    {
        $writer = Mockery::mock(ComposeWriter::class);
        $writer->shouldReceive('mergeAccountEnv')->once()->with($vars, $replaced);
        $writer->shouldReceive('mergeApiAccessEnv')->once()->andReturn(false);

        $runtime = Mockery::mock(Dind::class);
        $runtime->shouldReceive('environment')->andReturn($environment ?? Mockery::mock(ProjectEnvironment::class, ['refusedInComposeFiles' => []]));
        $runtime->shouldReceive('applyProjectEnvVars')->once();
        $runtime->shouldReceive('composeWriter')->twice()->andReturn($writer);
        $runtime->shouldReceive('system')->andReturn(new RecordingSystem);
        $runtime->shouldReceive('projectAction')->once()->with('up')->andReturn([
            'stdout' => '',
            'stderr' => $exitCode === 0 ? '' : 'compose up boom',
            'exit_code' => $exitCode,
        ]);
        if ($notRunning === null) {
            $runtime->shouldReceive('app')->andReturn(null);

            return $runtime;
        }
        $health = Mockery::mock(AppHealth::class);
        $health->shouldReceive('startFailure')->andReturn($notRunning);
        $runtime->shouldReceive('app')->andReturn(Mockery::mock(AbstractApplication::class));
        $runtime->shouldReceive('appHealth')->andReturn($health);

        return $runtime;
    }

    /** @return list<string> */
    private static function taskLogLines(Task $task): array
    {
        return TaskLog::query()->where('task_id', $task->id)->orderBy('id')->pluck('log')
            ->map(static fn (string $log): string => (string) (json_decode($log, true)['msg'] ?? $log))
            ->all();
    }

    /** @return list<string> */
    private static function warningCodes(User $user): array
    {
        return array_column($user->refresh()->getDeploymentWarnings(), 'code');
    }

    private function bindRuntime(User $user, Dind $runtime): void
    {
        $project = new class(new System, $user, $runtime) extends ProjectAggregate
        {
            public function __construct(System $system, User $model, private Runtime $fake)
            {
                parent::__construct($system, $model);
            }

            public function runtime(): Runtime
            {
                return $this->fake;
            }
        };
        $system = new class($project) extends System
        {
            public function __construct(private ProjectAggregate $project) {}

            public function project(User $model): ProjectAggregate
            {
                return $this->project;
            }
        };

        $this->app->instance(System::class, $system);
    }
}
