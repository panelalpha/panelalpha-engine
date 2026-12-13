<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateStaging;
use App\Jobs\PushState;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Project\ProjectRebuild;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A staging copy or push is refused while a backup or restore holds either
 * deploy lock, since both move the tree the copy reads or the push replaces.
 */
class StagingBusyHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> */
    private array $usernames = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->usernames as $username) {
            DeployLogger::deleteUserLogs($username);
        }
        parent::tearDown();
    }

    private function dindUser(string $prefix): User
    {
        $username = $prefix.bin2hex(random_bytes(4));
        $this->usernames[] = $username;

        return $this->makeUser($username, ['template' => 'dind']);
    }

    /**
     * @return array{User, User}
     */
    private function stagingPair(): array
    {
        $live = $this->dindUser('live');
        $staging = $this->dindUser('stg');

        $live->staging = $staging->id;
        $live->save();
        $staging->staging = $live->id;
        $staging->save();

        return [$live, $staging];
    }

    public function test_a_staging_copy_is_refused_while_a_backup_holds_the_lock(): void
    {
        $live = $this->dindUser('live');
        $lock = DeployLock::acquireFor($live->username, DeployLock::HOLDER_BACKUP);

        try {
            $response = $this->postJson("/api/projects/{$live->username}/staging", []);
        } finally {
            $lock->release();
        }

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project '{$live->username}' is busy: a backup is running.", $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
        $this->assertNull($live->refresh()->staging);
    }

    public function test_a_staging_push_is_refused_while_a_restore_holds_the_source_lock(): void
    {
        [$live, $staging] = $this->stagingPair();
        $lock = DeployLock::acquireFor($live->username, DeployLock::HOLDER_RESTORE);

        try {
            $response = $this->postJson("/api/projects/{$live->username}/push", ['target' => $staging->username]);
        } finally {
            $lock->release();
        }

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project '{$live->username}' is busy: a restore is running.", $response->json('message'));
        $this->assertNoPushStarted($staging);
    }

    public function test_a_staging_push_is_refused_while_the_target_has_a_backup(): void
    {
        [$live, $staging] = $this->stagingPair();
        $lock = DeployLock::acquireFor($staging->username, DeployLock::HOLDER_BACKUP);

        try {
            $response = $this->postJson("/api/projects/{$live->username}/push", ['target' => $staging->username]);
        } finally {
            $lock->release();
        }

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project '{$staging->username}' is busy: a backup is running.", $response->json('message'));
        $this->assertNoPushStarted($staging);
    }

    /**
     * Two push_to_live sent at once were both accepted and both PushState jobs ran: the idle check and the
     * start must be one step under the projects' locks. Here a rival push starts between the early check and the lock.
     */
    public function test_a_push_that_lost_the_race_to_the_projects_locks_is_a_409_and_queues_nothing(): void
    {
        [$live, $staging] = $this->stagingPair();
        $this->rivalUnderTheLock(static function () use ($live, $staging): void {
            $live->refresh()->mergeAsyncStatus(['push' => 'running', 'source' => 'api']);
            $live->save();
            Task::start(jobType: PushState::class, queue: 'default', username: $live->username, details: [
                'action' => 'push', 'source' => $staging->username, 'target' => $live->username,
            ]);
        });

        $response = $this->postJson("/api/projects/{$staging->username}/push", ['target' => $live->username]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertNothingPushed();
        $this->assertSame(1, Task::query()->where('job_type', PushState::class)->count(), 'only the rival');
    }

    public function test_a_push_takes_both_projects_locks_in_name_order(): void
    {
        [$live, $staging] = $this->stagingPair();
        $locked = [];
        $this->app->instance(ProjectRebuild::class, new class($locked) extends ProjectRebuild
        {
            /** @param list<string> $locked */
            public function __construct(private array &$locked) {}

            protected function lockQueue(DeployLogPaths $paths)
            {
                $this->locked[] = basename($paths->directory());

                return parent::lockQueue($paths);
            }
        });

        $response = $this->postJson("/api/projects/{$staging->username}/push", ['target' => $live->username]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $names = [$live->username, $staging->username];
        sort($names);
        $this->assertSame($names, $locked);
    }

    public function test_a_staging_copy_that_lost_the_race_to_the_projects_lock_is_refused_and_queues_nothing(): void
    {
        $live = $this->dindUser('live');
        $this->rivalUnderTheLock(function () use ($live): void {
            $rival = $this->dindUser('rival');
            $rival->staging = $live->id;
            $rival->save();
            Task::start(jobType: CreateStaging::class, queue: 'default', username: $rival->username, details: [
                'action' => 'staging', 'source' => $live->username, 'dest' => $rival->username,
            ]);
        });
        // No user and no group holds the generated name (getent answers 2 for a missing group).
        $broker = (new ScriptedBroker)->answer('users.uid', exit: 1)->answer('users.group', exit: 2);

        try {
            $response = $this->postJson("/api/projects/{$live->username}/staging", []);
        } finally {
            $broker->uninstall();
        }

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertNothingPushed();
        $this->assertSame(1, Task::query()->where('job_type', CreateStaging::class)->count(), 'only the rival');
        $this->assertSame(1, User::query()->where('staging', $live->id)->count(), 'only the rival');
    }

    /** $rival runs once, as the first queue lock is taken: what a request sent beside this one did after its early check. */
    private function rivalUnderTheLock(callable $rival): void
    {
        $this->app->instance(ProjectRebuild::class, new class($rival) extends ProjectRebuild
        {
            private bool $ran = false;

            /** @param callable(): void $rival */
            public function __construct(private $rival) {}

            protected function lockQueue(DeployLogPaths $paths)
            {
                if (! $this->ran) {
                    $this->ran = true;
                    ($this->rival)();
                }

                return parent::lockQueue($paths);
            }
        });
    }

    private function assertNoPushStarted(User $staging): void
    {
        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
        $this->assertNotSame('running', $staging->refresh()->asyncStatus()['push'] ?? null);
    }
}
