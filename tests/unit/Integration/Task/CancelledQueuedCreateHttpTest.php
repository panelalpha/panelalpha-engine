<?php

namespace Tests\Integration\Task;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Domain as DomainModel;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Services\Webserver;
use Illuminate\Filesystem\Filesystem;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A project create cancelled while it was still queued never ran the job that makes the account, so the cancel takes
 * the project's records with it; nothing on the host is touched, as nothing was made there.
 */
class CancelledQueuedCreateHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    /** Host probes that change nothing: answered from the test's own directory, and not counted as host calls. */
    private const PROBES = ['files.isDirectory', 'files.exists', 'files.isFile', 'files.isSymlink'];

    /** @var list<string> what the project's removal asked the host to change */
    private array $hostCalls = [];

    /** @var list<string> */
    private array $usernames = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->root = sys_get_temp_dir().'/pa-cancelled-create-'.bin2hex(random_bytes(4));
        $this->app->instance(System::class, $this->system());
    }

    protected function tearDown(): void
    {
        foreach ($this->usernames as $username) {
            DeployLogger::deleteUserLogs($username);
        }
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_cancelling_a_create_still_queued_removes_the_project_it_queued(): void
    {
        foreach (['default', 'dind'] as $template) {
            $user = $this->queuedCreate($template);
            $task = $this->createTask($user);

            $response = $this->postJson("/api/tasks/{$task->id}/cancel");

            $response->assertOk()->assertJsonPath('data.cancelled', true);
            $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status, $template);
            $this->assertNull(User::findByUsername($user->username), "{$template}: a project with no account is not kept");
            $this->assertSame(0, DomainModel::query()->where('user_id', $user->id)->count(), $template);
            $this->getJson("/api/projects/{$user->username}")->assertNotFound();
        }
        $this->assertSame([], $this->hostCalls, 'nothing was made on the host, so nothing there is removed');
    }

    public function test_cancelling_a_queued_create_through_deploy_cancel_removes_the_project_too(): void
    {
        $user = $this->queuedCreate('dind');
        $task = $this->createTask($user);

        $response = $this->postJson("/api/projects/{$user->username}/deploy-cancel");

        $response->assertOk()->assertJsonPath('data.task_id', $task->id);
        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertNull(User::findByUsername($user->username));
        $this->assertSame([], $this->hostCalls);
    }

    /**
     * The project directory holds the name on the host: a container create cancelled while queued must not make one on
     * its way out (the tunnel connector's conf did), or creating the same name again is refused as name_unavailable.
     */
    public function test_cancelling_a_queued_container_create_leaves_its_name_free_on_the_host(): void
    {
        $user = $this->queuedCreate('dind');
        $task = $this->createTask($user);

        $this->postJson("/api/tasks/{$task->id}/cancel")->assertOk();

        $this->assertNull(User::findByUsername($user->username));
        $this->assertDirectoryDoesNotExist($this->projectDir(), 'the cancel made the project directory, which holds the name');
        $this->assertSame([], $this->hostCalls);
    }

    /** A queued redeploy of a project that has its account cancels only the redeploy. */
    public function test_cancelling_a_queued_rebuild_keeps_the_project(): void
    {
        $user = $this->queuedCreate('dind');
        $task = Task::start(jobType: RebuildProject::class, queue: 'default', username: $user->username);

        $this->postJson("/api/tasks/{$task->id}/cancel")->assertOk();

        $this->assertNotNull(User::findByUsername($user->username));
    }

    /** A create the worker has taken has made, or is making, the account: its own rollback decides what is kept. */
    public function test_a_create_already_running_is_not_removed_by_its_cancel(): void
    {
        $user = $this->queuedCreate('dind');
        $task = $this->createTask($user);
        $task->markRunning('job-1');

        $this->postJson("/api/tasks/{$task->id}/cancel");

        $this->assertNotNull(User::findByUsername($user->username));
    }

    private function queuedCreate(string $template): User
    {
        $username = 'cq'.bin2hex(random_bytes(4));
        $this->usernames[] = $username;
        $user = $this->makeUser($username, ['template' => $template, 'UID' => 1001, 'GID' => 1001]);
        $this->makeMainDomain($user, "{$username}.example.test");

        return $user->refresh();
    }

    private function createTask(User $user): Task
    {
        return Task::start(
            jobType: DeployProject::class,
            queue: 'default',
            username: $user->username,
            details: ['username' => $user->username, 'domain' => $user->domain, 'action' => 'deploy'],
        );
    }

    private function system(): System
    {
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('deleteDomainsConfigs', 'deleteDomainsLogsDirs');

        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('webserver')->andReturn($webserver);
        $system->shouldReceive('projectDirPath')->andReturn($this->projectDir());
        $system->shouldReceive('projectHomeDirPath')->andReturn($this->root.'/home');
        $system->shouldReceive('runProcessOnHost')->andReturn(FakeProcess::of(1));
        $system->shouldReceive('runProcess', 'runProcessWithCallbacks')->andReturnUsing(fn (array $cmd): Process => $this->host($cmd));
        $system->shouldReceive('exec')->andReturnUsing(function (array $cmd): string {
            $this->hostCalls[] = 'host '.LocalRoot::action($cmd);

            return '';
        });
        $system->shouldReceive('rebuildAfterDomainsRemoved')->andReturnTrue();

        return $system;
    }

    private function projectDir(): string
    {
        return $this->root.'/engine';
    }

    /**
     * A probe answers what the test's directory holds, so a missing project directory reads as missing; a new folder
     * is made there, so one the code under test creates can be seen.
     *
     * @param  list<string>  $cmd
     */
    private function host(array $cmd): Process
    {
        $action = (string) LocalRoot::action($cmd);
        $paths = LocalRoot::values($cmd);
        if (in_array($action, self::PROBES, true)) {
            $path = $paths[0] ?? '';

            return FakeProcess::of($action === 'files.isDirectory' ? (is_dir($path) ? 0 : 1) : (file_exists($path) ? 0 : 1));
        }
        $this->hostCalls[] = 'host '.$action;
        if ($action === 'files.makeDirectories') {
            foreach ($paths as $path) {
                is_dir($path) || mkdir($path, 0755, true);
            }
        }

        return FakeProcess::ok();
    }
}
