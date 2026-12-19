<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Task\ProcessTreeKiller;
use App\Lib\Task\TaskCanceller;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * The name of a project being deleted is refused to a new project until the delete has ended. The delete removes the
 * row before its last steps, which work by name: a project created in between lost its home, its token scopes and its
 * vault entries to them, or failed with a raw host path and disappeared.
 */
class ProjectCreateDuringDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;
    use MockeryPHPUnitIntegration;

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->app->instance(ProjectCreator::class, new class extends ProjectCreator
        {
            public function deploy(User $user, ?DeployLogger $deployLogger): void {}
        });
        $this->name = 'gone' . bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->name);
        Setting::clearRuntimeSettings();
        app(DeployPlanContext::class)->clear();
        app(RecipeChoiceContext::class)->clear();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_create_under_the_name_is_refused_until_the_delete_has_ended(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'default']);
        $during = [];

        $this->deleter(function (User $deleted) use (&$during): void {
            DeployLogger::deleteUserLogs($deleted->username);
            $deleted->delete();
            foreach (['/api/projects', '/api/users'] as $uri) {
                $during[$uri] = $this->create($uri);
            }
        })->delete($user);

        foreach ($during as $uri => $response) {
            $this->assertSame(409, $response->getStatusCode(), $uri . ': ' . $response->getContent());
            $this->assertSame('project_busy', $response->json('code'), $uri);
            $this->assertSame("Project '{$this->name}' is being deleted. Wait for it to finish.", $response->json('message'), $uri);
        }
        $this->assertNull(User::findByUsername($this->name), 'no project was created under the name during the delete');
        Queue::assertNotPushed(DeployProject::class);

        $after = $this->create('/api/projects');

        $this->assertSame(202, $after->getStatusCode(), (string) $after->getContent());
        $this->assertNotNull(User::findByUsername($this->name));
    }

    private function create(string $uri): TestResponse
    {
        return $this->postJson($uri, ['name' => $this->name, 'domain' => $this->name . '.example.test', 'tunnel' => 'none']);
    }

    /** @param callable(User): void $destroy what the delete does where it tears the project down */
    private function deleter(callable $destroy): ProjectDeleter
    {
        $killer = Mockery::mock(ProcessTreeKiller::class);
        $killer->shouldNotReceive('kill');

        $deleter = new class (new TaskCanceller($killer), static fn (): bool => false) extends ProjectDeleter {
            /** @var callable(User): void */
            public $onDestroy;

            protected function destroy(User $user, bool $keepBackups): array
            {
                ($this->onDestroy)($user);

                return [];
            }
        };
        $deleter->onDestroy = $destroy;

        return $deleter;
    }
}
