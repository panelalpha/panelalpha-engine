<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\RestoreBackup;
use App\Models\Task;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A backup started 3 s before a Change Domain finished with a manifest that held the old `domain` beside the new
 * `main_domain` and `public_url`: the rename ran under the backup, as backup beside backup and backup
 * beside restore already did not. A new main domain is refused with 409 while a backup or restore of the project is
 * queued or running, and nothing of the project moves.
 */
class DomainRenameDuringBackupTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_a_rename_waits_for_no_backup_or_restore_of_the_project(): void
    {
        foreach (['alice' => [CreateBackup::class, Task::STATUS_QUEUED], 'carol' => [RestoreBackup::class, Task::STATUS_RUNNING]] as $name => [$job, $status]) {
            $this->makeMainDomain($this->makeUser($name, ['template' => 'wordpress'], "{$name}-old.test"), "{$name}-old.test");
            $task = Task::start(jobType: $job, queue: 'default', username: $name, details: ['backup_id' => 1]);
            $task->status = $status;
            $task->save();

            $this->putJson("/api/projects/{$name}", ['domain' => "{$name}-new.test"])
                ->assertStatus(409)
                ->assertJsonPath('message', fn (string $message): bool => str_contains($message, "Project '{$name}' is busy"));

            $project = User::findByUsernameOrFail($name);
            $this->assertSame("{$name}-old.test", $project->domain, $job);
            $this->assertSame("{$name}-old.test", $project->getMainDomain()?->domain, $job);
        }
    }

    public function test_the_same_name_and_another_projects_backup_are_not_refused(): void
    {
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'old.test'), 'old.test');
        $this->makeUser('bob', ['template' => 'wordpress'], 'bob.test');
        Task::start(jobType: CreateBackup::class, queue: 'default', username: 'alice');

        $this->putJson('/api/projects/alice', ['domain' => 'OLD.test'])->assertOk();
        $this->putJson('/api/projects/bob', ['email' => 'bob@example.test'])->assertOk();

        $this->assertSame('old.test', User::findByUsernameOrFail('alice')->domain);
    }
}
