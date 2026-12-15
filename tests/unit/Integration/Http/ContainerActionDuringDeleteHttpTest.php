<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProjectBusyException;
use App\Http\Controllers\User\ContainerController;
use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\User;
use App\System;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A compose action a delete of the project cuts short fails on the containers the delete is removing. It is answered as
 * the delete leaves the project, 409 while it runs and 404 once it is gone, not as Docker refusing the action.
 */
class ContainerActionDuringDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;

    public const DOCKER_TEXT = "Container project-s26-1 Restarting\nContainer project-s44-1 Restarting";

    private string $tmpRoot;

    private string $username;

    /** @var null|callable(): mixed what the delete does while the action runs */
    public $meanwhile = null;

    private ?DeployLock $delete = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        $this->username = 'cad'.bin2hex(random_bytes(4));
        $this->tmpRoot = sys_get_temp_dir().'/pa-container-delete-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/users/'.$this->username, 0777, true);
        mkdir($this->tmpRoot.'/home/'.$this->username.'/project', 0777, true);
        file_put_contents($this->tmpRoot.'/users/'.$this->username.'/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->tmpRoot.'/home/'.$this->username.'/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $test = $this;
        $this->app->instance(System::class, new class($this->tmpRoot, $test) extends System
        {
            public function __construct(private string $root, private ContainerActionDuringDeleteHttpTest $test) {}

            public function engineDirPath(): string
            {
                return $this->root;
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->deleteMeanwhile();

                throw new RuntimeException(ContainerActionDuringDeleteHttpTest::DOCKER_TEXT);
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->test->deleteMeanwhile();

                return FakeProcess::failed(ContainerActionDuringDeleteHttpTest::DOCKER_TEXT);
            }
        });

        $this->withoutMiddleware(Authenticate::class);
        $this->makeUser($this->username, ['template' => 'dind', 'UID' => 1000, 'GID' => 1000, 'deploy_strategy' => 'compose']);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->username);
        exec('rm -rf '.escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function deleteMeanwhile(): void
    {
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        if ($meanwhile !== null) {
            $meanwhile();
        }
    }

    /** The reported case: the delete starts while the action runs, and the action fails on the containers it removes. */
    public function test_a_project_action_a_delete_started_under_is_a_409_saying_so(): void
    {
        $this->meanwhile = fn () => $this->delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);

        try {
            $response = $this->postJson("/api/projects/{$this->username}/containers/action", ['action' => 'stop']);
        } finally {
            $this->delete?->release();
        }

        $this->assertNotNull($this->delete, 'the action reached the account');
        $this->assertBeingDeleted($response);
    }

    public function test_a_service_action_a_delete_started_under_is_a_409_saying_so(): void
    {
        $this->meanwhile = fn () => $this->delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);

        try {
            $response = $this->postJson("/api/projects/{$this->username}/containers/app/action", ['action' => 'restart']);
        } finally {
            $this->delete?->release();
        }

        $this->assertNotNull($this->delete, 'the action reached the account');
        $this->assertBeingDeleted($response);
    }

    public function test_an_action_asked_for_while_a_delete_runs_is_a_409_saying_so(): void
    {
        $delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);

        try {
            $response = $this->postJson("/api/projects/{$this->username}/containers/action", ['action' => 'restart']);
        } finally {
            $delete->release();
        }

        $this->assertBeingDeleted($response);
    }

    public function test_a_project_action_whose_project_was_deleted_under_it_is_not_found(): void
    {
        $this->meanwhile = fn () => User::query()->where('username', $this->username)->delete();

        $this->postJson("/api/projects/{$this->username}/containers/action", ['action' => 'stop'])
            ->assertNotFound()
            ->assertExactJson(['message' => 'Project not found']);
    }

    private function assertBeingDeleted(TestResponse $response): void
    {
        $response->assertStatus(409)
            ->assertJsonPath('problems.0.code', ProjectBusyException::CODE)
            ->assertJsonPath('message', "Project '{$this->username}' is being deleted. Wait for it to finish.");
        $this->assertNotSame(ContainerController::ACTION_FAILED, $response->json('code'));
        $this->assertStringNotContainsString('Docker refused', (string) $response->getContent());
    }

    public function test_a_failure_with_no_delete_still_names_dockers_reason(): void
    {
        $response = $this->postJson("/api/projects/{$this->username}/containers/action", ['action' => 'stop']);

        $response->assertStatus(409);
        $this->assertStringNotContainsString('being deleted', (string) $response->getContent());
    }
}
