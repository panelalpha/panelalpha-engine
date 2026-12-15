<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use App\Models\Task;
use App\System;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A redeploy asked for while the PHP webserver is being switched is refused as the switch's other writes are (a
 * domain, a create): it would build the project for a webserver not set up yet, and its render ended by sending
 * every PHP site to the new webserver before any of them was moved onto it.
 */
class ProjectRebuildDuringWebserverSwitchHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        $this->app->instance(System::class, new class () extends System {
            public function isChangeWebserverScriptRunning(): bool
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_rebuild_is_a_409_and_queues_nothing(): void
    {
        $this->makeUser('swrebuild', ['template' => 'php']);

        $this->postJson('/api/projects/swrebuild/rebuild')
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
    }

    public function test_an_archive_deploy_is_a_409_and_queues_nothing(): void
    {
        $this->makeUser('swarchive', ['template' => 'dind']);

        $this->postJson('/api/projects/swarchive/deploy-archive', ['zip_path' => '/project/app.zip'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        Queue::assertNothingPushed();
        $this->assertSame(0, Task::query()->count());
    }
}
