<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Models\Task;
use App\Models\User;
use App\System;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A suspend or unsuspend of a project a restore or staging copy is still writing is refused, whatever its runtime: the
 * work carried on under the suspended project, and a restore or copy making the project then saved it active while
 * its site showed the suspended page.
 */
class ProjectSuspendWhileBeingWrittenHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->app->instance(System::class, new FileLoginsSystem());
    }

    public function test_a_suspend_of_a_project_whose_restore_into_is_queued_is_refused(): void
    {
        $target = $this->restoreIntoTarget('dst');
        $restore = $this->task(RestoreBackupInto::class, 'dst', ['source' => 'src', 'target' => 'dst', 'backup_id' => 7]);

        $response = $this->putJson('/api/projects/dst/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', ProjectBusyException::TASK);
        $response->assertJsonPath('problems.0.task_id', $restore->id);
        $this->assertSame('pending', $target->refresh()->status);
    }

    public function test_a_suspend_of_a_project_made_for_a_restore_into_whose_task_is_not_queued_yet_is_refused(): void
    {
        $target = $this->restoreIntoTarget('dst');

        $response = $this->putJson('/api/projects/dst/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('being restored from a backup', (string) $response->json('message'));
        $this->assertSame('pending', $target->refresh()->status);
    }

    public function test_an_unsuspend_of_a_project_whose_restore_into_is_queued_is_refused(): void
    {
        $target = $this->restoreIntoTarget('dst');
        $this->task(RestoreBackupInto::class, 'dst', ['source' => 'src', 'target' => 'dst', 'backup_id' => 7]);

        $response = $this->putJson('/api/projects/dst/unsuspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('pending', $target->refresh()->status);
    }

    public function test_a_suspend_of_a_staging_destination_still_being_copied_is_refused(): void
    {
        $live = $this->makeUser('live', ['template' => 'default']);
        $destination = $this->makeUser('livestg', ['template' => 'default', 'async_status' => ['staging' => 'running', 'source' => 'api']]);
        $destination->status = 'pending';
        $destination->staging = $live->id;
        $destination->save();

        $response = $this->putJson('/api/projects/livestg/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project 'livestg' is busy: a staging copy is running. Wait for it to finish.", $response->json('message'));
        $this->assertSame('pending', $destination->refresh()->status);
    }

    public function test_a_suspend_of_a_php_hosting_project_during_its_restore_is_refused(): void
    {
        $user = $this->makeUser('shop', ['template' => 'default']);
        $user->status = 'active';
        $user->save();
        $restore = $this->task(RestoreBackup::class, 'shop', ['backup_id' => 3]);
        $restore->markRunning('job-1');

        $response = $this->putJson('/api/projects/shop/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString("restore task {$restore->id} is running", (string) $response->json('message'));
        $this->assertSame('active', $user->refresh()->status);
    }

    public function test_an_unsuspend_of_a_php_hosting_project_with_a_queued_restore_is_refused(): void
    {
        $user = $this->makeUser('shop', ['template' => 'default']);
        $user->status = 'suspended';
        $user->save();
        $restore = $this->task(RestoreBackup::class, 'shop', ['backup_id' => 3]);

        $response = $this->putJson('/api/projects/shop/unsuspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.task_id', $restore->id);
        $this->assertSame('suspended', $user->refresh()->status);
    }

    /** What a restore-into saves before it queues its task. */
    private function restoreIntoTarget(string $username): User
    {
        $target = $this->makeUser($username, ['template' => 'default', 'async_status' => ['restore' => 'pending']]);
        $target->status = 'pending';
        $target->save();

        return $target;
    }

    private function task(string $jobType, string $username, array $details): Task
    {
        return Task::start(jobType: $jobType, queue: 'default', username: $username, details: $details);
    }
}
