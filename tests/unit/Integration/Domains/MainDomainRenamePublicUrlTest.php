<?php

namespace Tests\Integration\Domains;

use App\Http\Middleware\Authenticate;
use App\Jobs\RebuildProject;
use App\Lib\Domains\MainDomainRename;
use App\Lib\Project\ProjectRebuild;
use App\Models\Domain as DomainModel;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Domain as ProjectDomain;
use ArrayObject;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Renaming a main domain carries the project's public-URL env overrides to the new domain and redeploys a container
 * project, so a freed old name a later tenant adds never receives the app's own links or the tokens in them.
 */
class MainDomainRenamePublicUrlTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Queue::fake();
    }

    public function test_a_rename_carries_the_app_url_override_and_redeploys_the_container(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'app_port' => 8080], 'old.test');
        $this->makeMainDomain($user, 'old.test');
        $user->setEnvVars(['APP_URL' => 'https://old.test'], null);
        $user->save();
        $this->bindVhosts($user, new ArrayObject);

        MainDomainRename::applyAndRedeploy($user, 'new.test');

        $renamed = User::findByUsernameOrFail('alice');
        $this->assertSame('new.test', $renamed->domain);
        $this->assertSame('https://new.test', $renamed->getEnvVars()['APP_URL'] ?? null);
        Queue::assertPushed(RebuildProject::class);
    }

    public function test_a_rename_while_routing_a_deploy_carries_the_override_without_queueing_another_deploy(): void
    {
        $user = $this->makeUser('bob', ['template' => 'dind', 'app_port' => 8080], 'old.test');
        $this->makeMainDomain($user, 'old.test');
        $user->setEnvVars(['APP_URL' => 'https://old.test'], null);
        $user->save();
        $this->bindVhosts($user, new ArrayObject);

        MainDomainRename::apply($user, 'new.test');

        $this->assertSame('https://new.test', $user->getEnvVars()['APP_URL'] ?? null);
        Queue::assertNotPushed(RebuildProject::class);
    }

    public function test_a_rename_of_a_project_without_an_app_queues_no_deploy(): void
    {
        $user = $this->makeUser('carol', ['template' => 'default'], 'old.test');
        $this->makeMainDomain($user, 'old.test');
        $this->bindVhosts($user, new ArrayObject);

        $this->assertNull(MainDomainRename::applyAndRedeploy($user, 'new.test'));
        Queue::assertNotPushed(RebuildProject::class);
    }

    public function test_the_answer_of_a_rename_names_the_redeploy_it_queued(): void
    {
        $this->withoutMiddleware(Authenticate::class);
        $user = $this->makeUser('alice', ['template' => 'dind', 'app_port' => 8080], 'old.test');
        $this->makeMainDomain($user, 'old.test');
        $this->bindVhosts($user, new ArrayObject);

        $answer = $this->putJson('/api/projects/alice', ['domain' => 'new.test'])->assertOk();

        $task = Task::query()->sole();
        $answer->assertJsonPath('redeploy_task.id', $task->id)->assertJsonPath('task', null);
    }

    public function test_a_rename_while_a_deploy_of_the_container_project_waits_is_refused_and_changes_nothing(): void
    {
        $this->withoutMiddleware(Authenticate::class);
        $user = $this->makeUser('alice', ['template' => 'dind', 'app_port' => 8080], 'old.test');
        $this->makeMainDomain($user, 'old.test');
        $user->setEnvVars(['APP_URL' => 'https://old.test'], null);
        $user->save();
        $calls = new ArrayObject;
        $this->bindVhosts($user, $calls);
        $deploy = app(ProjectRebuild::class)->queue($user, ProjectRebuild::REBUILD, null, null, null);

        $this->putJson('/api/projects/alice', ['domain' => 'new.test', 'email' => 'ops@example.test'])
            ->assertStatus(409)
            ->assertJsonPath('task_id', $deploy->id);

        $kept = User::findByUsernameOrFail('alice');
        $this->assertSame(['old.test', $user->email], [$kept->domain, $kept->email]);
        $this->assertSame('https://old.test', $kept->getEnvVars()['APP_URL'] ?? null);
        $this->assertSame([], $calls->getArrayCopy());
        $this->assertSame(1, Task::query()->count());
    }

    private function bindVhosts(User $user, ArrayObject $calls): void
    {
        $project = new class(new System, $user, $calls) extends Project
        {
            public function __construct(System $system, User $user, private ArrayObject $calls)
            {
                parent::__construct($system, $user);
            }

            public function domain(DomainModel $domain): ProjectDomain
            {
                return new class($this, $domain, $this->calls) extends ProjectDomain
                {
                    public function __construct(Project $project, DomainModel $domain, private ArrayObject $calls)
                    {
                        parent::__construct($project, $domain);
                    }

                    public function create(bool $renderOnHost = true): void
                    {
                        $this->calls->append('create '.$this->model()->domain);
                    }

                    public function delete(bool $keepCertificate = false, bool $renderOnHost = true): void
                    {
                        $this->calls->append('delete '.$this->model()->domain);
                    }

                    public function rebuild(): void
                    {
                        $this->calls->append('rebuild '.$this->model()->domain);
                    }
                };
            }
        };

        $system = new class($project) extends System
        {
            public function __construct(private Project $fakeProject) {}

            public function project(User $model): Project
            {
                return $this->fakeProject;
            }
        };

        $this->app->instance(System::class, $system);
    }
}
