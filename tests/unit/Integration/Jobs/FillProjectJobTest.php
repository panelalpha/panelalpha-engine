<?php

namespace Tests\Integration\Jobs;

use App\Jobs\FillProject;
use App\Models\Task;
use App\Models\User;
use App\System\Project\EmptyTarget;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A fill that never starts or is refused leaves the project as it was: no recorded source, the reason on the task. */
class FillProjectJobTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->app->instance(EmptyTarget::class, new EmptyTarget(static fn (): bool => false));
        $this->makeMainDomain($this->makeUser('tpl'), 'tpl.example.test');
        $this->makeMainDomain($this->makeUser('shop', ['source' => ['type' => 'project', 'from' => 'tpl']]), 'shop.example.test');
    }

    public function test_a_fill_cancelled_while_queued_forgets_the_recorded_source(): void
    {
        $task = Task::start(jobType: FillProject::class, queue: 'default', username: 'shop');
        $this->assertTrue($task->cancelIfQueued());

        $this->app->call([(new FillProject('tpl', 'shop'))->attachTask($task->refresh()), 'handle']);

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertNull(User::findByUsernameOrFail('shop')->getDetails()['source'] ?? null);
    }

    public function test_a_fill_refused_when_it_runs_fails_its_task_and_forgets_the_recorded_source(): void
    {
        $task = Task::start(jobType: FillProject::class, queue: 'default', username: 'shop');

        try {
            $this->app->call([(new FillProject('tpl', 'shop'))->attachTask($task), 'handle']);
            $this->fail('the fill should have been refused');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('already holds a site', $e->getMessage());
        }

        $task->refresh();
        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertStringContainsString('already holds a site', (string) $task->details['error']);
        $this->assertNull(User::findByUsernameOrFail('shop')->getDetails()['source'] ?? null);
    }
}
