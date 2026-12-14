<?php

namespace Tests\Integration\Mcp;

use App\Auth\TokenAbilities;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\Task;
use Closure;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Support\Facades\Event;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A token that changes while an execute_tools batch runs: the calls after the change are held to the token as it is
 * then, not as it was when the batch started.
 */
class ExecuteToolsTokenChangeTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['mcp-tools.tool_search' => true]);
    }

    public function test_a_token_revoked_during_a_batch_runs_none_of_the_calls_after(): void
    {
        [$plain, $token] = $this->token(TokenAbilities::build(api: false, mcp: true));
        $task = $this->task(null);

        $out = $this->batch($plain, [$task, $task, $task], fn () => $token->forceFill(['revoked_at' => now()])->save());

        $this->assertStoppedAtTheSecondCall($out, 'was not run');
    }

    public function test_a_token_that_expires_during_a_batch_runs_none_of_the_calls_after(): void
    {
        [$plain, $token] = $this->token(TokenAbilities::build(api: false, mcp: true));
        $task = $this->task(null);

        $out = $this->batch($plain, [$task, $task, $task], fn () => $token->forceFill(['expires_at' => now()->subSecond()])->save());

        $this->assertStoppedAtTheSecondCall($out, 'was not run');
    }

    public function test_a_token_deleted_during_a_batch_runs_none_of_the_calls_after(): void
    {
        [$plain, $token] = $this->token(TokenAbilities::build(api: false, mcp: true));
        $task = $this->task(null);

        $out = $this->batch($plain, [$task, $task, $task], fn () => $token->delete());

        $this->assertStoppedAtTheSecondCall($out, 'was not run');
    }

    public function test_a_project_scope_narrowed_during_a_batch_refuses_the_call_on_the_removed_project(): void
    {
        [$plain, $token] = $this->token(TokenAbilities::build(api: false, mcp: true, projects: ['alice', 'bob']));
        $alice = $this->task('alice');
        $bob = $this->task('bob');

        $out = $this->batch($plain, [$alice, $bob, $alice], fn () => $token->forceFill([
            'abilities' => TokenAbilities::of($token)->withProjects(['alice']),
        ])->save());

        $this->assertStoppedAtTheSecondCall($out, 'GET /tasks/{id} is outside it');
    }

    public function test_a_command_limit_narrowed_during_a_batch_refuses_the_calls_it_no_longer_takes(): void
    {
        [$plain, $token] = $this->token(TokenAbilities::build(api: false, mcp: true, commands: ['task_get', 'task_log_list']));
        $task = $this->task(null);

        $out = $this->batch($plain, [$task, $task, $task], fn () => $token->forceFill([
            'abilities' => TokenAbilities::of($token)->withCommands(['task_log_list']),
        ])->save());

        $this->assertStoppedAtTheSecondCall($out, 'no longer take task_get');
    }

    public function test_a_batch_whose_token_does_not_change_runs_every_call(): void
    {
        [$plain] = $this->token(TokenAbilities::build(api: false, mcp: true, projects: ['alice']));
        $task = $this->task('alice');

        $out = $this->batch($plain, [$task, $task, $task], static fn () => null);

        $this->assertTrue($out['ok'], json_encode($out));
        $this->assertCount(3, $out['results']);
    }

    /** @param array<string, mixed> $out */
    private function assertStoppedAtTheSecondCall(array $out, string $refusal): void
    {
        $this->assertFalse($out['ok'], json_encode($out));
        $this->assertCount(2, $out['results'], json_encode($out));
        $this->assertFalse($out['results'][0]['isError'], json_encode($out['results'][0]));
        $this->assertTrue($out['results'][1]['isError'], json_encode($out['results'][1]));
        $this->assertStringContainsString($refusal, $out['results'][1]['content'][0]['text']);
        $this->assertSame([['index' => 2, 'name' => 'task_get']], $out['not_run'] ?? null);
    }

    /**
     * @param  array<int, string>  $abilities
     * @return array{0: string, 1: PersonalAccessToken}
     */
    private function token(array $abilities): array
    {
        $issued = Admin::rootAccount()->createToken('tests', $abilities);

        /** @var PersonalAccessToken $token */
        $token = $issued->accessToken;

        return [$issued->plainTextToken, $token];
    }

    private function task(?string $username): Task
    {
        return Task::start(jobType: 'App\\Jobs\\DeployProject', queue: 'default', username: $username);
    }

    /**
     * One execute_tools request running task_get on each task. $change runs once, as the first call's own API
     * request answers.
     *
     * @param  list<Task>  $tasks
     * @return array<string, mixed> the JSON execute_tools put in its text
     */
    private function batch(string $plain, array $tasks, Closure $change): array
    {
        $changed = false;
        Event::listen(ResponsePrepared::class, function (ResponsePrepared $event) use (&$changed, $change): void {
            if (! $changed && $event->request->is('api/tasks/*')) {
                $changed = true;
                $change();
            }
        });

        $calls = array_map(fn (Task $task): array => ['name' => 'task_get', 'arguments' => ['id' => $task->id]], $tasks);
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'execute_tools', 'arguments' => ['calls' => $calls]],
        ], JSON_THROW_ON_ERROR);

        $response = $this->call('POST', '/mcp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$plain,
        ], $body);

        $response->assertOk();
        $this->assertTrue($changed, 'The first call never reached the API.');

        return json_decode((string) $response->json('result.content.0.text'), true, 512, JSON_THROW_ON_ERROR);
    }
}
