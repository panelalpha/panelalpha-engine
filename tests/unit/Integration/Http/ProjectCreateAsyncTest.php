<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\LocalRoot;
use Tests\Support\TaskSchema;
use Tests\TestCase;

/**
 * Async POST /projects without running a real provision / deploy.
 */
class ProjectCreateAsyncTest extends TestCase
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

        // provision() asks whether the requested domain is taken before it
        // dispatches, so the table has to exist even when no row is inserted.
        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('domain');
            $table->string('type')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });

        Schema::create('tunnels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->foreignId('domain_id')->nullable();
            $table->string('provider')->nullable();
            $table->string('hostname')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });

        TaskSchema::migrate();

        $this->withoutMiddleware(Authenticate::class);
        LocalRoot::answerLocally();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_logs');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('tunnels');
        Schema::dropIfExists('domains');
        Schema::dropIfExists('users');
        \App\Models\Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    /** The body is documented as required: one sent with none at all made and deployed a project with every field generated. */
    public function test_a_call_with_no_body_at_all_is_refused_and_makes_nothing(): void
    {
        Queue::fake();

        $response = $this->call('POST', '/api/projects', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '');

        $this->assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'body');
        $response->assertJsonPath('problems.0.code', 'body_required');
        $this->assertSame(0, User::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_stream_header_is_rejected_before_provision(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/projects', [
            'username' => 'asyncuser',
            'email' => 'a@example.com',
        ], [
            'X-Deploy-Stream' => 'ndjson',
        ]);

        $response->assertStatus(400);
        Queue::assertNothingPushed();
    }

    public function test_validation_failure_does_not_dispatch(): void
    {
        Queue::fake();

        $response = $this->postJson('/api/projects', [
            'username' => 'ab',
            'email' => 'not-an-email',
        ]);

        $response->assertStatus(422);
        Queue::assertNothingPushed();
    }

    /**
     * The recipe id is checked before provision, so a bad one leaves no
     * account behind -- a retry under the same name would otherwise 422.
     */
    public function test_malformed_recipe_creates_no_account(): void
    {
        Queue::fake();

        foreach (['/api/projects', '/api/users'] as $uri) {
            $response = $this->postJson($uri, [
                'username' => 'recipeuser',
                'email' => 'r@example.com',
                'domain' => 'recipeuser.test',
                'tunnel' => 'none',
                'template' => 'dind',
                'recipe' => 'Laravel',
            ]);

            $response->assertStatus(422);
            $response->assertJsonValidationErrors('recipe');
            $this->assertFalse(User::query()->where('username', 'recipeuser')->exists(), $uri);
        }

        Queue::assertNothingPushed();
    }

    public function test_taken_username_does_not_dispatch(): void
    {
        Queue::fake();

        User::query()->create([
            'username' => 'takename',
            'domain' => 'takename.test',
            'email' => 't@example.com',
            'details' => [],
        ]);

        $response = $this->postJson('/api/projects', [
            'username' => 'takename',
            'email' => 't@example.com',
            'domain' => 'other.test',
            'tunnel' => 'none',
        ]);

        $response->assertStatus(422);
        Queue::assertNothingPushed();
        Queue::assertNotPushed(DeployProject::class);
    }

    /** A caller that sent `name` hears about `name`, not `username`. */
    public function test_a_taken_name_is_reported_under_the_field_sent(): void
    {
        Queue::fake();

        User::query()->create([
            'username' => 'takenname',
            'domain' => 'takenname.test',
            'email' => 't@example.com',
            'details' => [],
        ]);

        $response = $this->postJson('/api/projects', ['name' => 'takenname', 'tunnel' => 'none']);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'name');
        $response->assertJsonPath('problems.0.code', 'name_taken');
        Queue::assertNothingPushed();
    }

    /** A branch the remote does not have is refused before the account and its domain are made. */
    #[\PHPUnit\Framework\Attributes\Group('network')]
    public function test_a_branch_the_remote_lacks_is_refused_before_anything_is_created(): void
    {
        Queue::fake();
        // No git_token sent, so the probe runs anonymously.

        $response = $this->postJson('/api/projects', [
            'name' => 'branchprobe',
            'tunnel' => 'none',
            'git_repo' => 'https://github.com/octocat/Hello-World.git',
            'git_branch' => 'no-such-branch-xyz',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'git_branch');
        $response->assertJsonPath('problems.0.code', 'git_branch_not_found');
        $response->assertJsonPath('problems.0.examples.0', 'master');
        $this->assertFalse(User::query()->where('username', 'branchprobe')->exists());
        Queue::assertNothingPushed();
    }
}
