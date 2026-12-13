<?php

namespace Tests\Integration\Findings;

use App\Exceptions\DeployBusyException;
use App\Jobs\CreateBackup;
use App\Lib\Findings\Hints\FindingPresenter;
use App\Models\Task;
use Tests\TestCase;

/**
 * The busy 409 offers `POST /tasks/{id}/cancel` only for a task the cancel can stop: a running task that records no pid
 * is followed, never offered a cancel.
 */
class BusyCancelHintTest extends TestCase
{
    public function test_a_running_task_nothing_can_stop_is_not_offered_a_cancel(): void
    {
        $task = new Task;
        $task->forceFill(['id' => 2466, 'job_type' => CreateBackup::class, 'status' => Task::STATUS_RUNNING, 'pid' => null]);

        $busy = new DeployBusyException('shop', $task);
        [$problem] = FindingPresenter::problems([['field' => 'project', 'message' => $busy->getMessage()] + $busy->problem()], 'shop');

        $this->assertNotContains('cancel_task', array_column($problem['hints'], 'action'));
        $this->assertStringNotContainsString('cancel', $busy->getMessage());
        $this->assertSame(2466, $busy->problem()['task_id'] ?? null);
    }
}
