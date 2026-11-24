<?php

namespace Tests\Integration\Models;

use App\Models\Task;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A deploy's output is stored in the task as it came, and an app may print bytes that are not UTF-8. */
class TaskDetailsEncodingTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_output_that_is_not_utf8_is_stored_with_the_bad_bytes_replaced(): void
    {
        $task = Task::start(jobType: 'DeployProject', queue: 'default', username: 'shop', details: ['output' => "ok \xff\xfe end"]);
        $task->markRunning();
        $task->mergeDetails(['tail' => "line \xc3"]);

        $this->assertTrue($task->markFailed("dependency failed: \xe9t\xe9"));

        $details = Task::query()->findOrFail($task->id)->details;
        $this->assertSame("ok \u{FFFD}\u{FFFD} end", $details['output']);
        $this->assertSame("line \u{FFFD}", $details['tail']);
        $this->assertSame("dependency failed: \u{FFFD}t\u{FFFD}", $details['error']);
    }
}
