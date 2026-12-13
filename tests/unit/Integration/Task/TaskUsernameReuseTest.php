<?php

namespace Tests\Integration\Task;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Tasks are filed under a project's name. A delete frees the name, and a project created later with it listed and read
 * the earlier project's tasks, their details (the earlier domain) and their logs, through the task list, a token scoped
 * to the new project and the panel's task routes, which ask by name and check the task's `username`.
 */
class TaskUsernameReuseTest extends TestCase
{
    use InMemoryDatabase;

    private const SCOPED_TOKEN_ID = 914231;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_a_project_that_takes_a_freed_name_lists_only_its_own_tasks(): void
    {
        [$earlier, $own] = $this->reusedName();

        $listed = $this->getJson('/api/tasks?scope=all&username=hunt1423a')->assertOk();

        $this->assertSame([$own->id], array_column($listed->json('data'), 'id'));
        $this->assertNull($earlier->fresh()?->username, 'the earlier task is kept, filed under no project');
        $this->assertSame('hunt1423a', $own->fresh()?->username);
    }

    public function test_the_earlier_task_read_by_id_no_longer_names_the_new_project(): void
    {
        [$earlier] = $this->reusedName();

        $read = $this->getJson("/api/tasks/{$earlier->id}")->assertOk();

        $this->assertArrayHasKey('username', $read->json('data'));
        $this->assertNull($read->json('data.username'));
    }

    public function test_a_token_scoped_to_the_new_project_lists_none_of_the_earlier_projects_tasks(): void
    {
        [, $own] = $this->reusedName();
        $this->actingAsToken(TokenAbilities::build(api: true, mcp: false, projects: ['hunt1423a']));

        $listed = $this->getJson('/api/tasks')->assertOk();

        $this->assertSame([$own->id], array_column($listed->json('data'), 'id'));
    }

    /**
     * Project A runs a deploy and is deleted; project B takes its name and runs its own.
     *
     * @return array{Task, Task} A's task and B's
     */
    private function reusedName(): array
    {
        $earlierProject = $this->makeUser('hunt1423a', [], 'hunt1423a.example.test');
        $earlier = Task::start(DeployProject::class, 'default', 'hunt1423a', [
            'username' => 'hunt1423a',
            'domain' => 'hunt1423a.example.test',
            'action' => 'deploy',
        ]);
        $earlier->forceFill(['status' => Task::STATUS_COMPLETED])->save();
        $earlierProject->delete();

        $this->assertInstanceOf(User::class, $this->makeUser('hunt1423a', [], 'hunt1423b3.example.test'));
        $own = Task::start(DeployProject::class, 'default', 'hunt1423a', [
            'username' => 'hunt1423a',
            'domain' => 'hunt1423b3.example.test',
            'action' => 'deploy',
        ]);

        return [$earlier, $own];
    }

    /**
     * @param  list<string>  $abilities
     */
    private function actingAsToken(array $abilities): void
    {
        $token = new PersonalAccessToken;
        $token->forceFill([
            'id' => self::SCOPED_TOKEN_ID,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'project-scoped',
            'token' => hash('sha256', 'task-username-reuse'),
            'abilities' => $abilities,
        ]);

        $admin = new Admin(['name' => 'root']);
        $admin->id = 1;
        $admin->withAccessToken($token);

        Auth::guard('api')->setUser($admin);
        Auth::setUser($admin);
        request()->setUserResolver(fn () => $admin);
    }
}
