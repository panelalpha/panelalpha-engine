<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\PushState;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A push whose job never reaches the queue (the engine stopped mid-request) leaves no task and no running push behind:
 * either would keep both projects busy for good, as nothing would ever run or retire them.
 */
class PushStartIsAtomicTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_a_push_whose_job_cannot_be_queued_leaves_no_task_and_both_projects_idle(): void
    {
        [$live, $stg] = $this->pair();
        Queue::swap(new class($this->app) extends QueueFake
        {
            public function push($job, $data = '', $queue = null)
            {
                throw new \RuntimeException('The queue is not reachable.');
            }
        });

        $this->postJson("/api/projects/{$live->username}/push", ['target' => $stg->username])->assertStatus(500);

        $this->assertSame(0, Task::query()->where('job_type', PushState::class)->count());
        $this->assertNull($stg->refresh()->asyncStatus()['push'] ?? null);

        Queue::fake();
        $this->postJson("/api/projects/{$live->username}/push", ['target' => $stg->username])->assertStatus(202);
        Queue::assertPushed(PushState::class);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function pair(): array
    {
        $live = $this->makeUser('live', ['mysql_prefix' => 'live_']);
        $stg = $this->makeUser('stg', ['mysql_prefix' => 'stg_']);
        $stg->staging = $live->id;
        $stg->save();

        return [$live->refresh(), $stg->refresh()];
    }
}
