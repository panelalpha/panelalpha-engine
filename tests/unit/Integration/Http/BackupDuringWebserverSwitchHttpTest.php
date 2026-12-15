<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\Task;
use App\System;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A switch rebuilds every PHP hosting project in turn under its deploy lock. A backup of one accepted with 202 while
 * the switch ran failed later on that lock ("A deployment is already running for this user."), so it is refused as the
 * switch's other writes are. A container project is not rebuilt by a switch, and its backup is still taken.
 */
class BackupDuringWebserverSwitchHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        $this->app->instance(System::class, new class () extends System {
            public function isChangeWebserverScriptRunning(): bool
            {
                return true;
            }
        });

        $this->storageRoot = sys_get_temp_dir().'/pa-backup-switch-'.bin2hex(random_bytes(4));
        mkdir($this->storageRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->storageRoot));
        parent::tearDown();
    }

    public function test_a_backup_of_a_php_hosting_project_is_a_409_and_queues_nothing(): void
    {
        $user = $this->makeUser('swbackup', ['template' => 'default']);

        $this->postJson('/api/projects/swbackup/backups', ['container' => (string) $this->localContainer()->id])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
        $this->assertSame(0, BackupRecord::query()->where('user_id', $user->id)->count());
    }

    public function test_a_backup_of_a_container_project_is_still_queued(): void
    {
        $this->makeUser('swdocker', ['template' => 'dind']);

        $response = $this->postJson('/api/projects/swdocker/backups', ['container' => (string) $this->localContainer()->id]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(CreateBackup::class);
    }

    private function localContainer(): BackupContainer
    {
        $container = new BackupContainer();
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = $this->storageRoot;
        $container->credentials = null;
        $container->save();

        return $container;
    }
}
