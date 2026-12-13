<?php

namespace Tests\Integration\Task;

use App\Http\Middleware\Authenticate;
use App\Lib\Task\LogStreamLimiter;
use App\Models\Task;
use App\Models\TaskLog;

/**
 * A task log stream holds a php-fpm worker for the whole life of the task, as a
 * container log stream does for its follow, so both share one cap that keeps the
 * API, the panel and the site-password gate answering.
 */
class TaskLogStreamLimitTest extends SqliteTaskTestCase
{
    /** @var list<resource> */
    private array $held = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        @mkdir(LogStreamLimiter::directory(), 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->held as $handle) {
            LogStreamLimiter::release($handle);
        }
        $this->held = [];

        foreach (glob(LogStreamLimiter::directory() . '/slot-*') ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_it_refuses_a_new_stream_once_the_slots_are_taken(): void
    {
        // Take every slot the limiter will hand out, as live streams would.
        for ($i = 0; $i < LogStreamLimiter::MAX_CONCURRENT; $i++) {
            $handle = LogStreamLimiter::acquire();
            $this->assertNotNull($handle, "slot {$i} should be free");
            $this->held[] = $handle;
        }

        $this->assertSame(LogStreamLimiter::MAX_CONCURRENT, LogStreamLimiter::active());

        $task = Task::start(jobType: 'App\\Jobs\\RebuildJob', queue: 'default');

        $response = $this->get('/api/tasks/' . $task->id . '/logs/stream');

        $response->assertStatus(503);
        $this->assertSame(LogStreamLimiter::MESSAGE, $response->json('message'));
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    /** The cap was sized for a pool of five; it must stay a small share of the pool core really runs. */
    public function test_the_cap_leaves_most_of_core_s_php_fpm_workers_free(): void
    {
        $pool = (string) file_get_contents(dirname(__DIR__, 4) . '/config/core/php-fpm-pool.conf');
        $this->assertSame(1, preg_match('/^pm\.max_children\s*=\s*(\d+)/m', $pool, $m));

        $this->assertGreaterThan(0, LogStreamLimiter::MAX_CONCURRENT);
        $this->assertLessThanOrEqual(intdiv((int) $m[1], 4), LogStreamLimiter::MAX_CONCURRENT);
    }

    /** A task stream refused because container streams hold the slots says that the slots are shared. */
    public function test_the_refusal_says_task_and_container_streams_share_the_slots(): void
    {
        $this->assertStringContainsString('task and container log streams share', LogStreamLimiter::MESSAGE);
        $this->assertStringContainsString('task and container log streams share', LogStreamLimiter::CONTAINER_MESSAGE);
    }

    /** The slot is counted while held and free again once released. */
    public function test_a_released_slot_is_reusable(): void
    {
        $first = LogStreamLimiter::acquire();
        $this->assertNotNull($first);
        $this->assertSame(1, LogStreamLimiter::active());

        LogStreamLimiter::release($first);
        $this->assertSame(0, LogStreamLimiter::active());

        $second = LogStreamLimiter::acquire();
        $this->assertNotNull($second);
        LogStreamLimiter::release($second);
    }

    /** A follower of a task that runs for hours held its worker and its slot for all of them. */
    public function test_a_stream_of_a_running_task_ends_at_its_bound_and_says_where_to_resume(): void
    {
        config(['system.log_stream_seconds' => 0]);
        $task = Task::start(jobType: 'App\\Jobs\\RebuildJob', queue: 'default');
        $line = TaskLog::create(['task_id' => $task->id, 'log' => 'still working']);

        $response = $this->get('/api/tasks/' . $task->id . '/logs/stream');

        $response->assertStatus(200);
        $body = $response->streamedContent();
        $this->assertStringContainsString('"log":"still working"', $body);
        $this->assertStringEndsWith('{"type":"reconnect","after_id":' . $line->id . "}\n", $body);
        $this->assertStringNotContainsString('"type":"finish"', $body);
        $this->assertSame(0, LogStreamLimiter::active(), 'the slot is released when the stream ends');
    }

    /** With a free slot the stream still opens -- the cap is not a blanket refusal. */
    public function test_a_stream_opens_while_a_slot_is_free(): void
    {
        $task = Task::start(jobType: 'App\\Jobs\\RebuildJob', queue: 'default');
        $task->markCompleted();

        $response = $this->get('/api/tasks/' . $task->id . '/logs/stream');

        $response->assertStatus(200);
        $this->assertStringContainsString('"type":"finish"', $response->streamedContent());
        $this->assertSame(0, LogStreamLimiter::active(), 'the slot is released when the stream ends');
    }
}
