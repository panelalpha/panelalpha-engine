<?php

namespace Tests\Integration\Models;

use App\Exceptions\MissingLinuxUserException;
use App\Jobs\DeployProject;
use App\Models\Task;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A new project answers before its first deploy has made its Linux user. A file call then was told to rebuild the
 * project, which only queues behind the create that makes the user.
 */
class LinuxIdsWhileCreatingTest extends TestCase
{
    use InMemoryDatabase;

    private const WHILE_CREATING = "Project 'shop' has no Linux user yet: it is still being created. Try again once its create task has finished.";

    private const REBUILD = "Project 'shop' has no Linux user recorded; rebuild it to create one.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_project_whose_first_deploy_is_queued_says_it_is_still_being_created(): void
    {
        $user = $this->makeUser('shop');
        Task::start(DeployProject::class, 'default', 'shop');

        $this->assertSame(self::WHILE_CREATING, $this->refusal($user));
    }

    public function test_a_project_whose_first_deploy_is_running_says_so_too(): void
    {
        $user = $this->makeUser('shop');
        $task = Task::start(DeployProject::class, 'default', 'shop');
        $task->status = Task::STATUS_RUNNING;
        $task->save();

        $this->assertSame(self::WHILE_CREATING, $this->refusal($user));
    }

    public function test_a_copy_or_restore_still_pending_says_so_too(): void
    {
        $user = $this->makeUser('shop');
        $user->status = 'pending';
        $user->save();

        $this->assertSame(self::WHILE_CREATING, $this->refusal($user));
    }

    public function test_a_project_with_no_create_running_is_still_told_to_rebuild(): void
    {
        $user = $this->makeUser('shop');
        $task = Task::start(DeployProject::class, 'default', 'shop');
        $task->status = Task::STATUS_FAILED;
        $task->save();

        $this->assertSame(self::REBUILD, $this->refusal($user));
    }

    private function refusal(User $user): string
    {
        try {
            $user->refresh()->linuxIds();
        } catch (MissingLinuxUserException $e) {
            return $e->getMessage();
        }
        $this->fail('ids were returned for a project without a Linux user');
    }
}
