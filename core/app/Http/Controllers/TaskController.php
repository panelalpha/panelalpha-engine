<?php

namespace App\Http\Controllers;

use App\Auth\SystemProjects;
use App\Auth\TokenAbilities;
use App\Http\Controllers\Concerns\StreamsNdjson;
use App\Http\Requests\TaskListRequest;
use App\Http\Requests\TaskLogPageRequest;
use App\Http\Resources\TaskLogCollection;
use App\Http\Resources\TaskLogResource;
use App\Http\Resources\TaskResource;
use App\Http\Resources\TaskSummaryCollection;
use App\Http\Responses\Refusal;
use App\Lib\Task\LogStreamLimiter;
use App\Lib\Task\ProcessTreeKiller;
use App\Lib\Task\TaskCanceller;
use App\Lib\Task\TaskLogPage;
use App\Models\Task;
use App\Models\TaskLog;
use App\System;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TaskController extends Controller
{
    use StreamsNdjson;

    /** Silence after which the log stream checks that its reader is still there. */
    public const STREAM_HEARTBEAT_SECONDS = 2;

    private const AFTER_ID_DESCRIPTION = 'The offset cursor: only log rows with an id above it are returned. '
        .'Start at 0, then send the `next_after_id` of the previous page.';

    private const LIMIT_DESCRIPTION = 'Log rows in one page, 1 to '.TaskLogPage::MAX_LIMIT.'. '
        .TaskLogPage::DEFAULT_LIMIT.' rows of typical deploy output are about 100 KB.';

    private float $lastFrameAt = 0.0;

    /**
     * The id comes from the path as a string: one that is not digits, or too long for an int, is no task's, and as an
     * `int` parameter it was a TypeError (500) before this could answer.
     */
    private function taskOr404(string $id): Task
    {
        $task = preg_match('/^[0-9]{1,18}$/D', $id) === 1 ? Task::find((int) $id) : null;
        if (! $task || ! self::mayRead($task, TokenAbilities::forCurrentRequest())) {
            abort(new JsonResponse(['message' => 'Not found'], 404));
        }

        return $task;
    }

    /**
     * A token limited to part of the API reads the tasks it started and the engine's own, as GET /tasks lists them for
     * it (and scope=all is refused to it): another token's task, on a project it may reach, was hidden from the list
     * and still read in full, logs included, by its id.
     */
    private static function mayRead(Task $task, TokenAbilities $abilities): bool
    {
        return $abilities->isUnrestricted()
            || $task->api_token_id === null
            || (int) $task->api_token_id === Task::currentTokenId();
    }

    /** The `since` filter, or a 422. An array counts as no filter. */
    private function since(Request $request): int|string|null
    {
        $since = $request->query('since');
        if (is_array($since)) {
            return null;
        }

        if (! Task::isSince($since)) {
            abort(new JsonResponse(['message' => Task::SINCE_EXPECTED], 422));
        }

        return $since;
    }

    #[OA\Get(
        path: '/tasks',
        summary: 'List tasks newest first, filtered by project, status, action or time',
        description: 'Covers every queued job on the engine, not only deploys. `scope=mine` (the default) shows the '
            .'tasks the calling token started plus engine-originated work (deploy hooks, schedules, CLI) on projects '
            .'it may reach; `scope=all` shows every task and is refused with 403 for a token limited to part of the '
            .'API. `status` takes a comma list of queued, running, completed, failed, cancelled; `active` is '
            .'shorthand for queued, running. `action` matches details.action, for example deploy, rebuild, staging, '
            .'push, backup, restore or attach_source. A deleted project\'s tasks stay listed under its name, the record '
            .'of what was done to it, until the engine\'s operator prunes them.',
        security: [['bearerAuth' => []]],
        tags: ['Tasks'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'action', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'since', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'scope', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['mine', 'all'], default: 'mine')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 50, maximum: 200, minimum: 1)),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of task summaries', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/TaskSummary')),
                    new OA\Property(property: 'meta', type: 'object'),
                    new OA\Property(property: 'links', type: 'object'),
                ],
            )),
            new OA\Response(response: 403, description: 'scope=all was asked for with a limited token', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(TaskListRequest $request): TaskSummaryCollection
    {
        $abilities = TokenAbilities::forCurrentRequest();
        $this->refuseScopeAllUnlessUnrestricted($request, $abilities);

        $query = Task::query()->orderByDesc('id');
        $this->applyFilters($query, $request);
        $this->applyScope($query, $request, $abilities);

        return new TaskSummaryCollection($query->paginate($request->perPage())->withQueryString());
    }

    private function refuseScopeAllUnlessUnrestricted(TaskListRequest $request, TokenAbilities $abilities): void
    {
        if ($request->scope() !== TaskListRequest::SCOPE_ALL || $abilities->isUnrestricted()) {
            return;
        }

        abort(new JsonResponse(['message' => 'This token is limited to part of the API, so it may not read every task.'], 403));
    }

    /**
     * @param  Builder<Task>  $query
     */
    private function applyFilters(Builder $query, TaskListRequest $request): void
    {
        $filters = $request->validated();

        if (isset($filters['username'])) {
            // A project name is lower case and resolves in any case; a task holds the name as stored.
            $query->where('username', strtolower((string) $filters['username']));
        }
        if (isset($filters['action'])) {
            $query->where('details->action', $filters['action']);
        }
        if ($request->statuses() !== []) {
            $query->whereIn('status', $request->statuses());
        }
        if ($request->sinceAt() !== null) {
            $query->where('updated_at', '>=', $request->sinceAt());
        }
    }

    /**
     * @param  Builder<Task>  $query
     */
    private function applyScope(Builder $query, TaskListRequest $request, TokenAbilities $abilities): void
    {
        $this->applyProjectReach($query, $abilities);

        if ($request->scope() === TaskListRequest::SCOPE_ALL) {
            return;
        }

        $tokenId = Task::currentTokenId();
        $query->where(function (Builder $caller) use ($tokenId): void {
            $caller->where('api_token_id', $tokenId)
                ->orWhereNull('api_token_id');
        });
    }

    /**
     * @param  Builder<Task>  $query
     */
    private function applyProjectReach(Builder $query, TokenAbilities $abilities): void
    {
        $projects = $abilities->projects();
        if ($projects !== null) {
            $query->whereIn('username', $projects);
        }
        SystemProjects::forRequest()->withoutHidden($query);
    }

    #[OA\Get(
        path: '/tasks/{id}',
        summary: 'Poll a task status and new log lines after a cursor',
        description: 'Returns the task and a page of at most `limit` log rows after `after_id`. While `more` '
            .'is true there are rows after this page: ask again with `after_id` set to `next_after_id`. A failed task '
            .'carries the reason as the sentence `details.error` and, when the failure has a stable code, as '
            .'`details.error_code` (for example `checksum_mismatch`, `template_exists`, `template_changed`, '
            .'`backup_changed`): match the code, never the sentence. A failure without a code has no `error_code`. A '
            .'`backup_key_mismatch` also carries `details.key_fingerprint`, the fingerprint of the backup key the '
            .'manifest needs, as the 409 of the call does.',
        x: ['mcp-description' => 'Returns the task and a page of at most `limit` log rows after `after_id`. While '
            .'`more` is true there are rows after this page: ask again with `after_id` set to `next_after_id`. '
            .'A deploy or rebuild usually takes a few minutes, a clone or staging copy about as long as its files '
            .'take to copy, and either can run past ten minutes on a large app: keep polling every 20-30 seconds '
            .'until `status` is `completed` or `failed` (or `cancelled`) and do not answer the user before that. A '
            .'failed task has the reason in details.error and, when it has a stable code, in details.error_code; a '
            .'backup_key_mismatch also has details.key_fingerprint, the backup key to set.'],
        security: [['bearerAuth' => []]],
        tags: ['Tasks'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(
                name: 'after_id',
                in: 'query',
                required: false,
                description: self::AFTER_ID_DESCRIPTION,
                schema: new OA\Schema(type: 'integer', default: 0, minimum: 0),
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                required: false,
                description: self::LIMIT_DESCRIPTION,
                schema: new OA\Schema(type: 'integer', default: TaskLogPage::DEFAULT_LIMIT, maximum: TaskLogPage::MAX_LIMIT, minimum: 1),
                x: ['mcp-default' => TaskLogPage::DEFAULT_LIMIT],
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Task status and log page', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Task not found', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $id, TaskLogPageRequest $request): TaskResource|JsonResponse
    {
        $task = $this->taskOr404($id);

        return new TaskResource($task, $request->afterId(), $request->limit());
    }

    #[OA\Get(
        path: '/tasks/{id}/logs',
        description: 'Pass `since` as unix seconds or an ISO datetime to keep only rows '
            .'with created_at greater than that instant. Pass `after_id` to skip rows at '
            .'or below that id (needed when many lines share the same second). Both filters '
            .'AND together. A page holds at most `limit` rows; while `meta.more` is true there are '
            .'rows after it: ask again with `after_id` set to `meta.next_after_id`. Prefer this over '
            .'the logs embedded in GET /tasks/{id} when polling by time.',
        summary: 'Page of task log lines after a timestamp and/or id cursor',
        security: [['bearerAuth' => []]],
        tags: ['Tasks'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(
                name: 'since',
                in: 'query',
                required: false,
                schema: new OA\Schema(oneOf: [
                    new OA\Schema(type: 'integer', description: 'Unix timestamp (seconds)'),
                    new OA\Schema(type: 'string', description: 'ISO datetime'),
                ]),
                x: ['mcp-description' => 'Unix seconds or an ISO datetime, as a string: "1794523990" or "2026-11-11T10:00:00Z".'],
            ),
            new OA\Parameter(
                name: 'after_id',
                in: 'query',
                required: false,
                description: self::AFTER_ID_DESCRIPTION,
                schema: new OA\Schema(type: 'integer', default: 0, minimum: 0),
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                required: false,
                description: self::LIMIT_DESCRIPTION,
                schema: new OA\Schema(type: 'integer', default: TaskLogPage::DEFAULT_LIMIT, maximum: TaskLogPage::MAX_LIMIT, minimum: 1),
                x: ['mcp-default' => TaskLogPage::DEFAULT_LIMIT],
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Log page', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
                    new OA\Property(property: 'meta', type: 'object'),
                ],
            )),
            new OA\Response(response: 404, description: 'Task not found', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function logs(string $id, TaskLogPageRequest $request): TaskLogCollection|JsonResponse
    {
        $task = $this->taskOr404($id);

        $page = TaskLogPage::read($task, $request->afterId(), $this->since($request), $request->limit());

        return new TaskLogCollection($page, $task->status);
    }

    #[OA\Get(
        path: '/tasks/{id}/logs/stream',
        description: 'Chunked NDJSON without Content-Length. Each log line is one JSON object; '
            .'a final `{"type":"finish","status":"..."}` frame closes the stream when the task '
            .'is terminal and no further lines remain. While the task logs nothing, a `{"type":"heartbeat"}` '
            .'frame follows every 2 seconds without a line; skip it. Optional `since` / `after_id` skip the '
            .'backlog. A stream ends after '.LogStreamLimiter::MAX_SECONDS.' seconds with '
            .'`{"type":"reconnect","after_id":N}` while the task still runs: open the next one with that `after_id`. '
            .'Long-lived: MCP clients should poll GET /tasks/{id}/logs instead.',
        summary: 'Stream task log lines as NDJSON until the task finishes',
        // A tool answers once; this never does. task_log_list is the MCP way.
        x: ['mcp-hide' => true],
        security: [['bearerAuth' => []]],
        tags: ['Tasks'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(
                name: 'since',
                in: 'query',
                required: false,
                schema: new OA\Schema(oneOf: [
                    new OA\Schema(type: 'integer'),
                    new OA\Schema(type: 'string'),
                ]),
            ),
            new OA\Parameter(name: 'after_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 0)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'NDJSON log stream'),
            new OA\Response(response: 404, description: 'Task not found', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
            new OA\Response(response: 422, description: 'A negative or non-integer `after_id`, or a `since` that is no time', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'All log stream slots are in use', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
        ],
    )]
    /**
     * `after_id` is refused as GET /tasks/{id}/logs refuses it, before a stream slot is taken: it was read as another
     * value, so `after_id=-1` streamed from the first line.
     */
    public function streamLogs(string $id, Request $request): StreamedResponse|JsonResponse
    {
        $task = $this->taskOr404($id);
        $request->validate(['after_id' => ['sometimes', 'nullable', 'integer', 'min:0']]);
        $since = $this->since($request);

        $slot = LogStreamLimiter::acquire();
        if ($slot === null) {
            return $this->tooManyStreams($task);
        }

        $afterId = (int) $request->query('after_id', 0);

        return $this->ndjsonStream($task, $afterId, $since, $slot);
    }

    /** A stream holds a worker for the task's whole life, so streams are capped and log followers cannot take every worker. */
    private function tooManyStreams(Task $task): JsonResponse
    {
        return Refusal::json(503, 'task', LogStreamLimiter::CODE, LogStreamLimiter::MESSAGE, $task->username, ['task_id' => $task->id], ['Retry-After' => '5']);
    }

    /**
     * The streamed response, which frees its limiter slot when it ends. Anything that can refuse the
     * request must run before this: a throw inside the callback comes after the 200 headers.
     *
     * @param  resource  $slot
     */
    private function ndjsonStream(Task $task, int $afterId, int|string|null $since, $slot): StreamedResponse
    {
        return self::ndjsonResponse(function () use ($task, $afterId, $since, $slot) {
            try {
                $this->streamTaskLogs($task, $afterId, $since);
            } finally {
                LogStreamLimiter::release($slot);
            }
        });
    }

    /**
     * The NDJSON frames a log stream emits, until the task is terminal and no
     * further lines remain. Once a line gives an id cursor the `since` filter is
     * dropped, so lines sharing that second are not fetched again.
     */
    private function streamTaskLogs(Task $task, int $afterId, int|string|null $since): void
    {
        $this->dropOutputBuffers();
        $this->lastFrameAt = microtime(true);
        $deadline = $this->lastFrameAt + self::streamSeconds();
        $cursor = $afterId;
        $sinceCursor = $since;

        while (! connection_aborted()) {
            $task->refresh();
            $page = $task->logsPage($cursor, $sinceCursor);

            $lastId = $this->emitLogLines($page);
            if ($lastId !== null) {
                $cursor = $lastId;
                $sinceCursor = null;
            }

            if ($page->isEmpty() && $task->isTerminal()) {
                $this->emitFrame([
                    'type' => 'finish',
                    'status' => $task->status,
                ]);

                return;
            }
            if (microtime(true) >= $deadline) {
                $this->emitFrame(['type' => 'reconnect', 'after_id' => $cursor]);

                return;
            }
            if ($page->isEmpty()) {
                $this->waitQuietly();
            }
        }
    }

    /** A follower of a task that runs for hours would otherwise hold its worker and its slot for all of them. */
    private static function streamSeconds(): float
    {
        $seconds = config('system.log_stream_seconds');

        return is_numeric($seconds) ? (float) $seconds : (float) LogStreamLimiter::MAX_SECONDS;
    }

    /**
     * @param  iterable<TaskLog>  $page
     * @return ?int the id of the last line emitted, null when there was none
     */
    private function emitLogLines(iterable $page): ?int
    {
        $lastId = null;
        foreach ($page as $row) {
            $parsed = TaskLogResource::parsePayload($row->log);
            $this->emitFrame([
                'id' => $row->id,
                'log' => $parsed['msg'],
                'level' => $parsed['level'],
                'stage' => $parsed['stage'],
                'created_at' => optional($row->created_at)?->toIso8601String(),
            ]);
            $lastId = (int) $row->id;
        }

        return $lastId;
    }

    /**
     * PHP learns the client left only when a write fails, so a quiet task gets heartbeats;
     * otherwise this worker stays busy until the task logs again.
     */
    private function waitQuietly(): void
    {
        if (microtime(true) - $this->lastFrameAt >= self::STREAM_HEARTBEAT_SECONDS) {
            $this->emitFrame(['type' => 'heartbeat']);
        }
        usleep(200000);
    }

    /** @param array<string, mixed> $frame */
    private function emitFrame(array $frame): void
    {
        echo json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        if (! app()->runningUnitTests()) {
            flush();
        }
        $this->lastFrameAt = microtime(true);
    }

    #[OA\Post(
        path: '/tasks/{id}/cancel',
        summary: 'Cancel a queued or running task; kill the work subprocess if it still matches',
        security: [['bearerAuth' => []]],
        tags: ['Tasks'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Task cancelled', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Task not found', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
            new OA\Response(response: 409, description: 'Task cannot be cancelled', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
        ],
    )]
    public function cancel(string $id): JsonResponse
    {
        $task = $this->taskOr404($id);

        $canceller = new TaskCanceller(new ProcessTreeKiller(new System));
        $result = $canceller->cancel($task);
        if (! $result['cancelled']) {
            return new JsonResponse(['message' => $result['message']], 409);
        }

        return new JsonResponse(['data' => ['cancelled' => true]]);
    }
}
