<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\LocalRoot;
use Tests\Support\TaskSchema;
use Tests\TestCase;

/**
 * PUT /system/php-webserver answers 200 and rebuilds every project in the background. A project created meanwhile
 * failed half way (`cp: cannot stat '.../missing/httpd_config.conf'`) and left its cleanup failing too, so a create
 * is refused with a 409 before anything is provisioned.
 */
class ProjectCreateDuringWebserverSwitchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->string('domain')->nullable();
            $table->string('email')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });
        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('domain');
            $table->string('type')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });
        TaskSchema::migrate();

        $this->withoutMiddleware(Authenticate::class);
        LocalRoot::answerLocally();
        $this->app->instance(System::class, new class () extends System {
            public function isChangeWebserverScriptRunning(): bool
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_logs');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('domains');
        Schema::dropIfExists('users');
        \App\Models\Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_queued_create_is_a_conflict_and_provisions_nothing(): void
    {
        Queue::fake();

        $this->postJson('/api/projects', ['username' => 'switchuser', 'email' => 'a@example.com'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        Queue::assertNothingPushed();
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, DB::table('tasks')->count());
    }

    /**
     * A switch lasts from under a minute to several minutes (6 minutes measured with an image to pull), and a client
     * that waited the minute the refusal promised was refused again: it names where the end can be read instead.
     */
    public function test_the_refusal_promises_no_wait_and_says_where_the_end_of_the_switch_is_read(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/projects', ['username' => 'switchuser', 'email' => 'a@example.com'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        foreach ([$response->json('message'), $response->json('problems.0.message'), $response->json('errors.webserver.0')] as $message) {
            $this->assertIsString($message);
            $this->assertStringNotContainsString('minute', $message);
            $this->assertStringContainsString('latest_webserver_change', $message);
            $this->assertStringContainsString('GET /api/system/info', $message);
        }
    }

    public function test_a_copy_is_refused_before_it_looks_for_the_original(): void
    {
        Queue::fake();

        $this->postJson('/api/projects', ['source' => ['type' => 'project', 'from' => 'missing']])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        Queue::assertNothingPushed();
    }

    public function test_a_synchronous_create_is_a_conflict_and_provisions_nothing(): void
    {
        $this->postJson('/api/users', ['username' => 'switchuser', 'email' => 'a@example.com'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame(0, User::query()->count());
    }
}
