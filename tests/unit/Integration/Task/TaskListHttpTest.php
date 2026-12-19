<?php

namespace Tests\Integration\Task;

use App\Auth\TokenAbilities;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsureTokenMayUseApi;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Task;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\Integration\Task\Support\StubTaskJob;

class TaskListHttpTest extends SqliteTaskTestCase
{
    private const TOKEN_A = 900101;
    private const TOKEN_B = 900202;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username');
            $table->json('details')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    public function test_status_active_returns_the_unfinished_tasks_of_one_project(): void
    {
        $running = $this->task('alice', Task::STATUS_RUNNING, ['action' => 'deploy']);
        $queued = $this->task('alice', Task::STATUS_QUEUED, ['action' => 'rebuild']);
        $this->task('alice', Task::STATUS_COMPLETED, ['action' => 'deploy']);
        $this->task('bob', Task::STATUS_RUNNING, ['action' => 'deploy']);

        $response = $this->getJson('/api/tasks?username=alice&status=active');

        $response->assertStatus(200);
        $this->assertEqualsCanonicalizing([$running->id, $queued->id], $this->ids($response->json('data')));
    }

    /** `/api/projects/FRESH7DCK` answered the project while `?username=FRESH7DCK` listed none of its tasks. */
    public function test_the_username_filter_matches_the_project_in_any_letter_case(): void
    {
        $task = $this->task('alice', Task::STATUS_COMPLETED);
        $this->task('bob', Task::STATUS_COMPLETED);

        $response = $this->getJson('/api/tasks?username=ALICE');

        $response->assertStatus(200);
        $this->assertSame([$task->id], $this->ids($response->json('data')));
    }

    public function test_status_list_keeps_failed_and_cancelled(): void
    {
        $failed = $this->task('alice', Task::STATUS_FAILED);
        $cancelled = $this->task('alice', Task::STATUS_CANCELLED);
        $this->task('alice', Task::STATUS_COMPLETED);

        $response = $this->getJson('/api/tasks?status=failed,cancelled');

        $response->assertStatus(200);
        $this->assertEqualsCanonicalizing([$failed->id, $cancelled->id], $this->ids($response->json('data')));
    }

    public function test_pagination_returns_one_newest_row_and_the_total(): void
    {
        $older = $this->task('alice', Task::STATUS_COMPLETED);
        $newer = $this->task('alice', Task::STATUS_COMPLETED);

        $response = $this->getJson('/api/tasks?per_page=1');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 2);
        $response->assertJsonPath('meta.per_page', 1);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame($newer->id, $response->json('data.0.id'));
        $this->assertNotSame($older->id, $response->json('data.0.id'));
        $this->assertNotNull($response->json('links.next'));
    }

    /** The page links dropped the query: `next` of a filtered page led to page 2 of every task, 50 at a time. */
    public function test_the_page_links_keep_the_filters_and_page_size(): void
    {
        $this->task('alice', Task::STATUS_FAILED);
        $older = $this->task('alice', Task::STATUS_COMPLETED);
        $this->task('alice', Task::STATUS_COMPLETED);

        $next = (string) $this->getJson('/api/tasks?status=completed&per_page=1')->assertOk()->json('links.next');

        $this->assertStringContainsString('status=completed', $next);
        $this->assertStringContainsString('per_page=1', $next);
        $this->assertSame([$older->id], $this->ids($this->getJson($next)->assertOk()->json('data')));
    }

    public function test_action_matches_details_action(): void
    {
        $push = $this->task('alice', Task::STATUS_RUNNING, ['action' => 'push']);
        $this->task('alice', Task::STATUS_RUNNING, ['action' => 'deploy']);

        $response = $this->getJson('/api/tasks?action=push');

        $response->assertStatus(200);
        $this->assertSame([$push->id], $this->ids($response->json('data')));
    }

    public function test_since_filters_on_updated_at(): void
    {
        $old = $this->task('alice', Task::STATUS_COMPLETED);
        Task::query()->whereKey($old->id)->update(['updated_at' => now()->subDays(2)]);
        $fresh = $this->task('alice', Task::STATUS_COMPLETED);

        $since = urlencode(now()->subDay()->toIso8601String());
        $response = $this->getJson("/api/tasks?since={$since}");

        $response->assertStatus(200);
        $this->assertSame([$fresh->id], $this->ids($response->json('data')));
    }

    public function test_unknown_status_is_a_validation_error(): void
    {
        $this->getJson('/api/tasks?status=bogus')->assertStatus(422);
    }

    /** An id past PHP_INT_MAX or not a number never reaches `int $id`. */
    public function test_an_id_no_task_can_have_is_a_404_on_every_task_route(): void
    {
        foreach (['99999999999999999999', '9223372036854775808', 'abc', '1e3', '-1'] as $id) {
            $this->assertSame(404, $this->getJson("/api/tasks/{$id}")->status(), "GET {$id}");
            $this->assertSame(404, $this->getJson("/api/tasks/{$id}/logs")->status(), "logs {$id}");
            $this->assertSame(404, $this->getJson("/api/tasks/{$id}/logs/stream")->status(), "stream {$id}");
            $this->assertSame(404, $this->postJson("/api/tasks/{$id}/cancel")->status(), "cancel {$id}");
        }
        $this->getJson('/api/tasks/999999999999999999')->assertStatus(404);
    }

    /** `after_id=-1` streamed from the first line, where GET /tasks/{id}/logs refuses it. */
    public function test_an_after_id_the_stream_cannot_use_is_refused(): void
    {
        $task = $this->task('alice', Task::STATUS_COMPLETED);

        foreach (['-1', 'abc'] as $afterId) {
            $this->getJson("/api/tasks/{$task->id}/logs/stream?after_id={$afterId}")
                ->assertStatus(422)
                ->assertJsonValidationErrors('after_id');
        }
    }

    public function test_per_page_above_the_cap_is_a_validation_error(): void
    {
        $this->getJson('/api/tasks?per_page=201')->assertStatus(422);
    }

    /**
     * `page=PHP_INT_MAX` overflowed the offset to 0 and answered the first page's tasks under that
     * page number. The last page a list takes is PageNumber::MAX; past it is a field error, below it an empty page.
     */
    public function test_a_page_past_the_cap_is_a_validation_error_and_a_far_page_below_it_is_empty(): void
    {
        $this->task('alice', Task::STATUS_COMPLETED);

        $this->getJson('/api/tasks?page='.PHP_INT_MAX)->assertStatus(422)->assertJsonValidationErrors('page');
        $this->getJson('/api/tasks?page=1000000001')->assertStatus(422)->assertJsonValidationErrors('page');

        $far = $this->getJson('/api/tasks?page=1000000000')->assertStatus(200);
        $this->assertSame([], $far->json('data'));
    }

    public function test_scope_mine_hides_another_tokens_tasks_and_shows_engine_work(): void
    {
        $mine = $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);
        $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_B);
        $engine = $this->task('alice', Task::STATUS_COMPLETED);

        $this->actingAsToken(self::TOKEN_A);
        $response = $this->getJson('/api/tasks?scope=mine');

        $response->assertStatus(200);
        $this->assertEqualsCanonicalizing([$mine->id, $engine->id], $this->ids($response->json('data')));
    }

    public function test_scope_all_returns_every_tokens_tasks(): void
    {
        $mine = $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);
        $theirs = $this->task('bob', Task::STATUS_COMPLETED, tokenId: self::TOKEN_B);

        $this->actingAsToken(self::TOKEN_A);
        $response = $this->getJson('/api/tasks?scope=all');

        $response->assertStatus(200);
        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], $this->ids($response->json('data')));
    }

    public function test_scope_all_is_refused_for_a_limited_token(): void
    {
        $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);

        $this->actingAsToken(self::TOKEN_A, ['api', 'api:GET /tasks', 'api:GET /projects']);
        $response = $this->getJson('/api/tasks?scope=all');

        $response->assertStatus(403);
    }

    /**
     * A token limited to some MCP commands counted as unrestricted on the task routes, so it listed every task and
     * read and cancelled other tokens' tasks. It is limited there like a token limited to some REST routes.
     */
    public function test_a_command_limited_token_is_limited_on_the_task_routes(): void
    {
        // Its tool calls reach these routes through MCP; the REST surface check is not what is tested here.
        $this->withoutMiddleware(EnsureTokenMayUseApi::class);
        $mine = $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);
        $theirs = $this->task('bob', Task::STATUS_QUEUED, tokenId: self::TOKEN_B);
        $engine = $this->task('alice', Task::STATUS_COMPLETED);

        $this->actingAsToken(self::TOKEN_A, TokenAbilities::build(
            api: false,
            mcp: true,
            commands: ['task_list', 'task_get', 'task_log_list', 'task_cancel'],
        ));

        $this->getJson('/api/tasks?scope=all')->assertStatus(403);
        $this->assertEqualsCanonicalizing([$mine->id, $engine->id], $this->ids($this->getJson('/api/tasks?scope=mine')->json('data')));
        $this->getJson("/api/tasks/{$theirs->id}")->assertStatus(404);
        $this->getJson("/api/tasks/{$theirs->id}/logs")->assertStatus(404);
        $this->postJson("/api/tasks/{$theirs->id}/cancel")->assertStatus(404);
        $this->assertSame(Task::STATUS_QUEUED, $theirs->fresh()?->status);
        $this->getJson("/api/tasks/{$mine->id}")->assertOk()->assertJsonPath('data.id', $mine->id);
    }

    public function test_scope_all_is_refused_for_a_project_scoped_token(): void
    {
        $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);

        $this->actingAsToken(self::TOKEN_A, TokenAbilities::build(api: true, mcp: true, projects: ['alice']));
        $this->getJson('/api/tasks?scope=all')->assertStatus(403);
    }

    public function test_a_project_scoped_token_sees_only_its_projects_tasks(): void
    {
        $mine = $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);
        $this->task('bob', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);

        $this->actingAsToken(self::TOKEN_A, TokenAbilities::build(api: true, mcp: true, projects: ['alice']));
        $response = $this->getJson('/api/tasks?scope=mine');

        $response->assertStatus(200);
        $this->assertSame([$mine->id], $this->ids($response->json('data')));
    }

    /**
     * The list hid another token's task from a project-scoped token, while reading it by id, its logs and MCP's
     * task_get (the same route) answered it in full.
     */
    public function test_a_project_scoped_token_reads_by_id_only_the_tasks_its_list_shows(): void
    {
        $mine = $this->task('alice', Task::STATUS_COMPLETED, tokenId: self::TOKEN_A);
        $theirs = $this->task('alice', Task::STATUS_RUNNING, tokenId: self::TOKEN_B);
        $engine = $this->task('alice', Task::STATUS_COMPLETED);

        $this->actingAsToken(self::TOKEN_A, TokenAbilities::build(api: true, mcp: true, projects: ['alice']));

        $this->getJson("/api/tasks/{$theirs->id}")->assertStatus(404);
        $this->getJson("/api/tasks/{$theirs->id}/logs")->assertStatus(404);
        $this->getJson("/api/tasks/{$theirs->id}/logs/stream")->assertStatus(404);
        $this->postJson("/api/tasks/{$theirs->id}/cancel")->assertStatus(404);
        $this->assertSame(Task::STATUS_RUNNING, $theirs->fresh()?->status);

        $this->getJson("/api/tasks/{$mine->id}")->assertOk()->assertJsonPath('data.id', $mine->id);
        $this->getJson("/api/tasks/{$engine->id}")->assertOk()->assertJsonPath('data.id', $engine->id);
        $this->getJson("/api/tasks/{$mine->id}/logs")->assertOk();
    }

    public function test_an_unrestricted_token_reads_another_tokens_task_by_id(): void
    {
        $theirs = $this->task('bob', Task::STATUS_COMPLETED, tokenId: self::TOKEN_B);

        $this->actingAsToken(self::TOKEN_A);

        $this->getJson("/api/tasks/{$theirs->id}")->assertOk()->assertJsonPath('data.id', $theirs->id);
    }

    public function test_the_summary_names_the_action_and_token_and_omits_logs(): void
    {
        $this->task('alice', Task::STATUS_RUNNING, ['action' => 'staging'], tokenId: self::TOKEN_A);

        $this->actingAsToken(self::TOKEN_A);
        $response = $this->getJson('/api/tasks?scope=mine&username=alice');

        $response->assertStatus(200);
        $response->assertJsonPath('data.0.action', 'staging');
        $response->assertJsonPath('data.0.created_by_token_id', self::TOKEN_A);
        $response->assertJsonMissingPath('data.0.logs');
        $response->assertJsonMissingPath('data.0.next_after_id');
    }

    /**
     * @param array<int, mixed> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    private function task(
        string $username,
        string $status,
        array $details = [],
        ?int $tokenId = null
    ): Task {
        $task = Task::start(
            jobType: StubTaskJob::class,
            queue: 'default',
            username: $username,
            details: $details,
        );
        $task->status = $status;
        $task->api_token_id = $tokenId;
        if ($status === Task::STATUS_RUNNING) {
            $task->started_at = now();
        }
        if ($status === Task::STATUS_COMPLETED) {
            $task->completed_at = now();
        }
        $task->save();

        return $task;
    }

    /**
     * @param array<int, string> $abilities
     */
    private function actingAsToken(int $tokenId, array $abilities = ['api']): void
    {
        $token = new PersonalAccessToken();
        $token->forceFill([
            'id' => $tokenId,
            'tokenable_type' => Admin::class,
            'tokenable_id' => 1,
            'name' => 'list-test',
            'token' => hash('sha256', 'list-test-' . $tokenId),
            'abilities' => $abilities,
        ]);

        $admin = new Admin(['name' => 'root']);
        $admin->id = 1;
        $admin->withAccessToken($token);

        Auth::guard('api')->setUser($admin);
        Auth::setUser($admin);
    }
}
