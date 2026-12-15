<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CopyProject;
use App\Jobs\CreateStaging;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A staging copy or project copy runs as its destination's task while it reads the source's home, databases and
 * volumes, pausing and resuming the source's app: a rebuild, restore or second copy of the source beside it would
 * replace or restart what is being read, so each is refused with the 409 naming the copy.
 */
class CopySourceBusyHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_', 'UID' => 1001, 'GID' => 1001], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');

        $this->storageRoot = sys_get_temp_dir() . '/pa-copy-source-busy-' . bin2hex(random_bytes(4));
        mkdir($this->storageRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs('shop');
        LocalRoot::answerByBroker();
        exec('rm -rf ' . escapeshellarg($this->storageRoot));
        parent::tearDown();
    }

    public function test_a_rebuild_while_a_staging_copy_reads_the_project_is_a_409_naming_the_copy(): void
    {
        $copy = $this->copyReading('shop', CreateStaging::class, ['source' => 'shop']);

        $response = $this->postJson('/api/projects/shop/rebuild');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringStartsWith("Project 'shop' is busy: staging copy task {$copy->id} is running.", (string) $response->json('message'));
        Queue::assertNotPushed(RebuildProject::class);
    }

    public function test_a_rebuild_while_a_project_copy_reads_the_project_is_a_409_naming_the_copy(): void
    {
        foreach (['queued' => false, 'running' => true] as $state => $running) {
            $copy = $this->copyReading('shop', CopyProject::class, ['from' => 'shop'], $running);

            $response = $this->postJson('/api/projects/shop/rebuild');

            $this->assertSame(409, $response->getStatusCode(), $state . ': ' . $response->getContent());
            $this->assertStringStartsWith("Project 'shop' is busy: project copy task {$copy->id} is {$state}.", (string) $response->json('message'));
            $copy->markCompleted();
        }
        Queue::assertNotPushed(RebuildProject::class);
    }

    public function test_a_restore_while_a_project_copy_reads_the_project_is_a_409_naming_the_copy(): void
    {
        $user = $this->makeUser('blog', ['template' => 'default']);
        $backup = $this->completedBackup($user);
        $copy = $this->copyReading('blog', CopyProject::class, ['from' => 'blog']);

        $response = $this->postJson("/api/projects/blog/backups/{$backup->id}/restore", ['confirm' => true]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringStartsWith("Project 'blog' is busy: project copy task {$copy->id} is running.", (string) $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertNull($backup->refresh()->restoreStatus());
    }

    /** Each copy pauses the source and starts it again when it is done, under the other one's copy. */
    public function test_a_second_copy_while_a_project_copy_reads_the_source_is_a_409_naming_the_first(): void
    {
        $first = $this->copyReading('shop', CopyProject::class, ['from' => 'shop'], false);

        $response = $this->postJson('/api/projects', [
            'name' => 'shopcopy',
            'domain' => ['name' => 'copy.example.test'],
            'source' => ['type' => 'project', 'from' => 'shop'],
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringStartsWith("Project 'shop' is busy: project copy task {$first->id} is queued.", (string) $response->json('message'));
        $this->assertNull(User::findByUsername('shopcopy'));
        Queue::assertNotPushed(CopyProject::class);
    }

    public function test_a_rebuild_once_the_copy_has_finished_is_queued(): void
    {
        $this->copyReading('shop', CopyProject::class, ['from' => 'shop'])->markCompleted();
        $this->copyReading('shop', CreateStaging::class, ['source' => 'shop'])->markFailed('earlier');

        $response = $this->postJson('/api/projects/shop/rebuild');

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RebuildProject::class);
    }

    /**
     * The copy's task, filed under the copy's name as the real ones are.
     *
     * @param class-string $jobType
     * @param array<string, string> $details
     */
    private function copyReading(string $source, string $jobType, array $details, bool $running = true): Task
    {
        $task = Task::start(jobType: $jobType, queue: 'default', username: $source . 'copy' . bin2hex(random_bytes(3)), details: $details);
        if ($running) {
            $task->markRunning('job-' . $task->id);
        }

        return $task;
    }

    private function completedBackup(User $user): BackupRecord
    {
        $container = new BackupContainer();
        $container->name = 'store-' . bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = $this->storageRoot;
        $container->credentials = null;
        $container->save();

        $backup = BackupRecord::prepare($user, $container, 'api', kind: 'manual');
        $backup->setBackupStatus('completed');
        $backup->save();

        $key = $backup->username . '/' . $backup->id . '/home.tar.gz';
        $path = $this->storageRoot . '/' . $key;
        mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'stub-home');

        $item = new BackupItem();
        $item->backup_id = $backup->id;
        $item->remote_path = $key;
        $item->size_bytes = strlen('stub-home');
        $item->details = ['type' => 'files', 'name' => 'home', 'scope' => 'home', 'sha256' => hash('sha256', 'stub-home')];
        $item->save();

        return $backup->fresh(['container', 'items']);
    }
}
