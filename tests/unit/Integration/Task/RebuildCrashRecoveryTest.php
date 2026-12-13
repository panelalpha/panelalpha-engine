<?php

namespace Tests\Integration\Task;

use App\Http\Middleware\Authenticate;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\DeployStatus;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Task\TaskReconciler;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A worker killed during a project's first redeploy. The killed job's queue row stays reserved for a day, so the task
 * reads `running` for that day. The minutely `task:reconcile` retires it, and so does the next deploy asked for.
 */
class RebuildCrashRecoveryTest extends TestCase
{
    use InMemoryDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'queue.default' => 'database']);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        $this->user = $this->makeUser('crash' . bin2hex(random_bytes(3)), ['template' => 'dind']);
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        DeployLogger::deleteUserLogs($this->user->username);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    private function rebuild(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/projects/{$this->user->username}/rebuild");
    }

    /** The create finished an hour ago, its log left `waiting` for files, with no lock. */
    private function createWaitingForFiles(): string
    {
        $create = DeployLogger::start($this->user->username);
        $create->stage(DeployLogger::STAGE_PREPARING);
        $create->waitForFiles();
        $id = $create->getDeployId();
        unset($create);
        gc_collect_cycles();
        $status = new DeployStatus(new DeployLogPaths($this->user->username));
        $status->write(array_merge($status->read() ?? [], ['started_at' => time() - 3600]));

        return $id;
    }

    /**
     * A worker reserves the queued job and starts it, then is killed: its queue
     * row stays reserved, and its process is gone.
     */
    private function workerTakesItAndDies(int $taskId, ?\Closure $before = null, int $startedSecondsAgo = 300): Task
    {
        $row = DB::table('jobs')->orderBy('id')->first();
        DB::table('jobs')->where('id', $row->id)->update(['reserved_at' => time(), 'attempts' => 1]);

        $job = new RebuildProject($this->user->username);
        $job->taskId = $taskId;
        $job->markRunning();
        $task = Task::findOrFail($taskId);
        $task->job_id = (string) json_decode((string) $row->payload, true)['uuid'];
        $task->started_at = now()->subSeconds($startedSecondsAgo);
        $task->save();

        if ($before !== null) {
            $before($task);
        }

        // kill -9: the recorded worker is not that process any more.
        $task->refresh();
        $task->details = array_merge($task->details ?? [], [Task::WORKER => ['pid' => getmypid(), 'start' => '0']]);
        $task->save();
        gc_collect_cycles();

        return $task->refresh();
    }

    /** Started by the sweep; the deploy asked for next needs no sweep: it is accepted at once. */
    private function interruptedFirstRedeploy(int $startedSecondsAgo = 300): Task
    {
        $createId = $this->createWaitingForFiles();
        $queued = $this->rebuild();
        $this->assertSame(202, $queued->getStatusCode());

        $task = $this->workerTakesItAndDies((int) $queued->json('data.id'), function (Task $task) use ($createId): void {
            $logger = app(ProjectRebuild::class)->openLog($this->user, ProjectRebuild::REBUILD);
            $this->assertNotSame($createId, $logger->getDeployId(), 'the first redeploy opens its own log');
            $task->details = array_merge($task->details ?? [], ['deploy_id' => $logger->getDeployId()]);
            $task->save();
            $logger->info('Deploy started (source: rebuild)');
            $logger->stage(DeployLogger::STAGE_CLONING);
        }, $startedSecondsAgo);

        $this->assertTrue(TaskReconciler::queueCheck()($task));
        $this->assertSame(DeployLogger::STATUS_RUNNING, DeployLogger::readLatestFor($this->user->username)['status']);

        return $task;
    }

    public function test_a_worker_killed_mid_first_redeploy_is_retired_by_the_sweep(): void
    {
        $task = $this->interruptedFirstRedeploy();

        $this->assertSame(0, Artisan::call('task:reconcile', ['--older-than' => 120]));

        $task->refresh();
        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $task->details['error']);
        $this->assertSame(DeployLogger::STATUS_FAILED, DeployLogger::readLatestFor($this->user->username)['status']);
        $this->assertSame(202, $this->rebuild()->getStatusCode());
    }

    public function test_the_deploy_asked_for_after_the_worker_died_retires_its_task_and_is_accepted(): void
    {
        $task = $this->interruptedFirstRedeploy();

        $retry = $this->rebuild();

        $this->assertSame(202, $retry->getStatusCode(), (string) $retry->getContent());
        $this->assertNotSame($task->id, (int) $retry->json('data.id'));
        $task->refresh();
        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $task->details['error']);
    }

    /** The sweep's age guard is for a task its worker has not taken yet; one whose recorded worker died is retired at once. */
    public function test_the_sweep_retires_a_dead_workers_task_however_recently_it_started(): void
    {
        $task = $this->interruptedFirstRedeploy(startedSecondsAgo: 10);

        Artisan::call('task:reconcile', ['--older-than' => 120]);

        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $task->details['error']);
    }

    /**
     * A child the killed worker started (a build) inherited the deploy lock
     * and still runs: the task waits for it, then fails with the log's verdict.
     */
    public function test_a_build_the_dead_worker_left_running_is_waited_for(): void
    {
        $this->createWaitingForFiles();
        $queued = $this->rebuild();
        $child = null;
        $task = $this->workerTakesItAndDies((int) $queued->json('data.id'), function (Task $task) use (&$child): void {
            $child = app(ProjectRebuild::class)->openLog($this->user, ProjectRebuild::REBUILD);
            $task->details = array_merge($task->details ?? [], ['deploy_id' => $child->getDeployId()]);
            $task->save();
            $child->info('Continuing deploy with project files');
            $child->stage(DeployLogger::STAGE_RUNNING);
        });

        Artisan::call('task:reconcile', ['--older-than' => 120]);
        $this->assertSame(Task::STATUS_RUNNING, $task->refresh()->status, 'something still deploys');
        $this->assertSame(409, $this->rebuild()->getStatusCode());

        unset($child);
        gc_collect_cycles();
        Artisan::call('task:reconcile', ['--older-than' => 120]);

        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $task->details['error']);
        $this->assertSame(202, $this->rebuild()->getStatusCode());
    }

    /** Killed before it opened the log: nothing was deployed, and the create's log still waits. */
    public function test_a_worker_killed_before_it_opened_the_log_is_retired_too(): void
    {
        $createId = $this->createWaitingForFiles();
        $queued = $this->rebuild();
        $task = $this->workerTakesItAndDies((int) $queued->json('data.id'));

        Artisan::call('task:reconcile', ['--older-than' => 120]);

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertSame(TaskReconciler::ORPHAN_MESSAGE, $task->details['reconciled']);
        $latest = DeployLogger::readLatestFor($this->user->username);
        $this->assertSame([$createId, DeployLogger::STATUS_WAITING], [$latest['id'], $latest['status']], 'still waiting for files');
        $this->assertSame(202, $this->rebuild()->getStatusCode());
    }

    /** Without the sweep, the next rebuild retires it the same way and is accepted. */
    public function test_a_rebuild_after_a_worker_killed_before_it_opened_the_log_is_accepted(): void
    {
        $createId = $this->createWaitingForFiles();
        $queued = $this->rebuild();
        $task = $this->workerTakesItAndDies((int) $queued->json('data.id'));

        $this->assertSame(202, $this->rebuild()->getStatusCode());

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertSame(TaskReconciler::ORPHAN_MESSAGE, $task->details['reconciled']);
    }

    /** A template project's rebuild writes no deploy log at all. */
    public function test_a_template_rebuild_whose_worker_died_is_retired(): void
    {
        $this->user->setDetails(['template' => 'default']);
        $this->user->save();
        $queued = $this->rebuild();
        $task = $this->workerTakesItAndDies((int) $queued->json('data.id'));

        Artisan::call('task:reconcile', ['--older-than' => 120]);

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertSame(202, $this->rebuild()->getStatusCode());
    }

    /** The same sweep leaves a rebuild alone while its worker is alive. */
    public function test_a_rebuild_whose_worker_is_alive_is_left_running(): void
    {
        $queued = $this->rebuild();
        $row = DB::table('jobs')->orderBy('id')->first();
        DB::table('jobs')->where('id', $row->id)->update(['reserved_at' => time(), 'attempts' => 1]);
        $job = new RebuildProject($this->user->username);
        $job->taskId = (int) $queued->json('data.id');
        $job->markRunning();
        $task = Task::findOrFail($job->taskId);
        $task->job_id = (string) json_decode((string) $row->payload, true)['uuid'];
        $task->started_at = now()->subMinutes(5);
        $task->save();

        Artisan::call('task:reconcile', ['--older-than' => 120]);

        $this->assertSame(Task::STATUS_RUNNING, $task->refresh()->status);
        $this->assertSame(409, $this->rebuild()->getStatusCode());

        $task->started_at = now()->subSeconds(10);
        $task->save();
        Artisan::call('task:reconcile', ['--older-than' => 120]);
        $this->assertSame(Task::STATUS_RUNNING, $task->refresh()->status, 'a recent task with a live worker is still spared');
    }
}
