<?php

namespace Tests\Integration\Jobs;

use App\Jobs\FillProject;
use App\Models\Task;
use App\Models\User;
use App\System\Project\EmptyTarget;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A fill copies the project it was queued from, found by its row: a project deleted and made again under the name
 * since is never what lands in the target.
 */
class FillProjectSourceRecreatedJobTest extends TestCase
{
    use InMemoryDatabase;

    /** A target that refuses stops any fill that gets past the source check before it reaches the host. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->app->instance(EmptyTarget::class, new EmptyTarget(static fn (): bool => false));
        $this->makeMainDomain($this->makeUser('shop', ['source' => ['type' => 'project', 'from' => 'tpl']]), 'shop.example.test');
    }

    public function test_a_fill_whose_source_was_made_again_under_its_name_copies_nothing(): void
    {
        $queuedFrom = $this->makeUser('tpl');
        $queuedFromId = (int) $queuedFrom->getKey();
        $this->makeUser('blog');
        $queuedFrom->delete();
        $this->makeMainDomain($this->makeUser('tpl'), 'tpl.example.test');
        $task = Task::start(jobType: FillProject::class, queue: 'default', username: 'shop', details: ['from' => 'tpl']);

        try {
            $this->app->call([(new FillProject('tpl', 'shop', true, $queuedFromId))->attachTask($task), 'handle']);
            $this->fail('the fill went ahead');
        } catch (\Throwable $e) {
            $this->assertSame("Project 'tpl' was deleted after this fill was queued, so nothing was copied.", $e->getMessage());
        }

        $task->refresh();
        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame("Project 'tpl' was deleted after this fill was queued, so nothing was copied.", $task->details['error'] ?? null);
        $this->assertNull(User::findByUsernameOrFail('shop')->getDetails()['source'] ?? null);
    }
}
