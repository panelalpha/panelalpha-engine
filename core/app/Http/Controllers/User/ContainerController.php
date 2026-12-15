<?php

namespace App\Http\Controllers\User;

use App\Exceptions\DeployBusyException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Http\Controllers\Concerns\StreamsNdjson;
use App\Http\Controllers\Controller;
use App\Http\Resources\ContainerResource;
use App\Http\Responses\Refusal;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Project\LogTime;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Task\LogStreamLimiter;
use App\Models\User;
use App\OpenApi\ApiDefinitions;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\ContainerOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

class ContainerController extends Controller
{
    use StreamsNdjson;

    private bool $clientGone = false;

    private function getDind(string $username): Dind
    {
        $user = $this->projectOr404($username);
        if ($user->getTemplate() !== 'dind') {
            $this->refuseNonContainerProject();
        }

        $runtime = $user->project(app(System::class))->runtime();
        if (! $runtime instanceof Dind) {
            $this->refuseNonContainerProject();
        }

        return $runtime;
    }

    private function refuseNonContainerProject(): never
    {
        abort(new JsonResponse(['message' => 'Container management works only on container projects (template dind).'], 403));
    }

    private function isServiceName(string $service): bool
    {
        return (bool) preg_match(ContainerOperations::SERVICE_NAME, $service);
    }

    private function invalidServiceName(): JsonResponse
    {
        return new JsonResponse(['message' => 'Invalid service name'], 422);
    }

    /**
     * A deploy, backup or restore replaces ~/project and runs compose itself: an action beside it finds no compose file
     * or fights the deploy's own up/down, so it is refused with the 409 every other write answers while one runs.
     *
     * @param  callable(): array{stdout: string, stderr: string, exit_code: int}  $action
     * @return array{stdout: string, stderr: string, exit_code: int}
     */
    private function whileIdle(Dind $dind, callable $action): array
    {
        $username = (string) $dind->userModel()->username;
        try {
            $result = app(ProjectRebuild::class)->whileIdle($dind->userModel(), $action);
        } catch (DeployBusyException|ProblemException $e) {
            self::assertNotBeingDeleted($username);
            throw $e;
        }
        if ($result['exit_code'] !== 0) {
            self::assertNotBeingDeleted($username);
        }

        return $result;
    }

    public const ACTION_FAILED = 'container_action_failed';

    public const ACTION_TIMED_OUT = 'container_action_timed_out';

    /** Symfony's words for a process killed at its timeout, the one failure here that is the engine's and not Docker's. */
    private const TIMED_OUT = 'exceeded the timeout of';

    /**
     * A stop asked for is not a fault: the health sweep skips the project until it is started again. Docker refusing
     * the action (a service with no container to start, an image it cannot pull) is a 409 naming Docker's reason, not
     * a 500 that reads as the engine failing; only the engine's own time limit is a 504.
     *
     * @param  array{stdout: string, stderr: string, exit_code: int}  $result
     */
    private function actionResponse(Dind $dind, array $result, bool $stopsApp, string $what): JsonResponse
    {
        if ($result['exit_code'] === 0) {
            if ($stopsApp) {
                $dind->userModel()->markAppStoppedByRequest(true);
            }

            return new JsonResponse($result, 200);
        }

        $reason = self::firstLine($result['stderr']);
        if (str_contains($result['stderr'], self::TIMED_OUT)) {
            return new JsonResponse([
                'message' => "Docker did not finish {$what} within the engine's time limit.",
                'code' => self::ACTION_TIMED_OUT,
            ] + $result, 504);
        }

        return new JsonResponse([
            'message' => "Docker refused {$what}".($reason === '' ? '.' : ": {$reason}"),
            'code' => self::ACTION_FAILED,
        ] + $result, 409);
    }

    /**
     * An action that fails, or is refused, because a delete of the project holds its lock or has removed its containers
     * is answered as the delete leaves the project: 409 while it runs, 404 once it is gone. Anything else is left as it is.
     *
     * @throws ProjectBusyException
     */
    private static function assertNotBeingDeleted(string $username): void
    {
        if (DeployLock::heldBy($username) === DeployLock::HOLDER_DELETE) {
            throw ProjectBusyException::deleting($username);
        }
        if (! User::query()->where('username', $username)->exists()) {
            abort(new JsonResponse(['message' => 'Project not found'], 404));
        }
    }

    private static function firstLine(string $text): string
    {
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) !== '') {
                return trim($line);
            }
        }

        return '';
    }

    #[OA\Get(
        path: '/projects/{username}/containers',
        summary: 'List Docker containers of a project',
        security: [['bearerAuth' => []]],
        tags: ['Containers'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of containers', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Container'))],
            )),
        ],
    )]
    public function index(string $username): AnonymousResourceCollection
    {
        return ContainerResource::collection($this->getDind($username)->getContainers());
    }

    #[OA\Post(
        path: '/projects/{username}/containers/action',
        summary: 'Perform a project-level Docker Compose action',
        security: [['bearerAuth' => []]],
        tags: ['Containers'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['action'],
            properties: [new OA\Property(property: 'action', type: 'string', enum: ['up', 'stop', 'restart', 'down', 'pull'])],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Action result', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'exit_code', type: 'integer'),
                    new OA\Property(property: 'stdout', type: 'string'),
                    new OA\Property(property: 'stderr', type: 'string'),
                ],
            )),
            new OA\Response(response: 409, description: ApiDefinitions::PROTECTED_RESPONSE.' Also when Docker refused the action (code container_action_failed): message names its reason, and stdout, stderr and exit_code are as on a 200.', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 504, description: 'Docker did not finish the action within the engine\'s time limit (code container_action_timed_out).'),
        ],
    )]
    public function projectAction(string $username, Request $request): JsonResponse
    {
        /**
         * @var array{
         *   action: string
         * } $validated
         */
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['up', 'stop', 'restart', 'down', 'pull'])],
        ]);

        $dind = $this->getDind($username);
        $result = $this->whileIdle($dind, fn (): array => $dind->projectAction($validated['action']));

        return $this->actionResponse($dind, $result, in_array($validated['action'], ['stop', 'down'], true), "the project's {$validated['action']}");
    }

    #[OA\Post(
        path: '/projects/{username}/containers/{service}/action',
        summary: 'Perform a service-level Docker action',
        security: [['bearerAuth' => []]],
        tags: ['Containers'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'service', in: 'path', required: true, schema: new OA\Schema(type: 'string', example: 'web')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['action'],
            properties: [new OA\Property(property: 'action', type: 'string', enum: ['start', 'stop', 'restart'])],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Action result', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'exit_code', type: 'integer'),
                    new OA\Property(property: 'stdout', type: 'string'),
                ],
            )),
            new OA\Response(response: 409, description: ApiDefinitions::PROTECTED_RESPONSE.' Also when Docker refused the action (code container_action_failed): message names its reason, and stdout, stderr and exit_code are as on a 200.', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 504, description: 'Docker did not finish the action within the engine\'s time limit (code container_action_timed_out).'),
        ],
    )]
    public function serviceAction(string $username, string $service, Request $request): JsonResponse
    {
        if (! $this->isServiceName($service)) {
            return $this->invalidServiceName();
        }

        /**
         * @var array{
         *   action: string
         * } $validated
         */
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['start', 'stop', 'restart'])],
        ]);

        $dind = $this->getDind($username);
        $result = $this->whileIdle($dind, fn (): array => $dind->serviceAction($service, $validated['action']));

        return $this->actionResponse($dind, $result, $validated['action'] === 'stop', "the {$validated['action']} of service {$service}");
    }

    /** Docker's --since/--until: an RFC 3339 time, or a duration back from now ({@see LogTime::isValid()}). */
    private const LOG_TIME_EXPECTED = LogTime::EXPECTED;

    private const LOG_LINES_EXPECTED = 'a number of lines, at least 1; at most '.ContainerOperations::MAX_LOG_LINES.' are returned';

    #[OA\Get(
        path: '/projects/{username}/containers/{service}/logs',
        description: 'The last `lines` lines (at most 5000), optionally limited to `since` / `until`.',
        summary: 'Get logs from a Docker service',
        security: [['bearerAuth' => []]],
        tags: ['Containers'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'service', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 200, minimum: 1, maximum: 5000)),
            new OA\Parameter(name: 'since', description: 'Only lines written after this: '.self::LOG_TIME_EXPECTED.'.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'until', description: 'Only lines written before this: '.self::LOG_TIME_EXPECTED.'.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Service logs', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'string')],
            )),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function logs(string $username, string $service, Request $request): JsonResponse
    {
        if (! $this->isServiceName($service)) {
            return $this->invalidServiceName();
        }

        $times = $this->validateLogTimes($request, ['since', 'until']);
        $lines = $this->validateLogLines($request);

        $dind = $this->getDind($username);
        $logs = $dind->getServiceLogs($service, $lines, $times['since'], $times['until']);

        return new JsonResponse(['data' => $logs]);
    }

    #[OA\Get(
        path: '/projects/{username}/containers/{service}/logs/stream',
        description: 'Chunked NDJSON without Content-Length. Starts with the last `lines` lines (at most 5000, '
            .'optionally only those after `since`), then follows the log: one `{"line":"...","ts":"..."}` '
            .'object per line as the service writes it. While the service is quiet, a `{"type":"heartbeat"}` '
            .'frame follows every 2 seconds without a line; skip it. Ends after 10 minutes with a final '
            .'`{"type":"finish"}` frame, or at once when the client closes the connection. Container and task log '
            .'streams share '.LogStreamLimiter::MAX_CONCURRENT.' slots across the engine; with every slot open the '
            .'stream is refused with 503 `'.LogStreamLimiter::CONTAINER_CODE.'` and a Retry-After header. MCP clients '
            .'read GET /projects/{username}/containers/{service}/logs instead.',
        summary: 'Stream a Docker service log as NDJSON',
        // A tool answers once; this never does. container_service_logs is the MCP way.
        x: ['mcp-hide' => true],
        security: [['bearerAuth' => []]],
        tags: ['Containers'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'service', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'lines', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 200, minimum: 1, maximum: 5000)),
            new OA\Parameter(name: 'since', description: 'Only lines written after this: '.self::LOG_TIME_EXPECTED.'.', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'NDJSON log stream'),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'Every log stream slot is in use: `'.LogStreamLimiter::CONTAINER_CODE.'`, with Retry-After', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'code', type: 'string', example: LogStreamLimiter::CONTAINER_CODE),
                ],
            )),
        ],
    )]
    /**
     * A follow holds a php-fpm worker for up to ContainerOperations::FOLLOW_SECONDS, and core's pool has no request
     * timeout, so it takes a slot of the limiter task log streams use and is refused when none is free.
     */
    public function streamLogs(string $username, string $service, Request $request): StreamedResponse|JsonResponse
    {
        if (! $this->isServiceName($service)) {
            return $this->invalidServiceName();
        }

        $since = $this->validateLogTimes($request, ['since'])['since'];
        $lines = $this->validateLogLines($request);
        $dind = $this->getDind($username);
        $dind->assertServiceExists($service);

        $slot = LogStreamLimiter::acquire();
        if ($slot === null) {
            return Refusal::json(503, 'service', LogStreamLimiter::CONTAINER_CODE, LogStreamLimiter::CONTAINER_MESSAGE, $username, ['service' => $service], ['Retry-After' => '5']);
        }

        return $this->ndjsonStream($dind, $service, $lines, $since, $slot);
    }

    /**
     * Answers 200 before the follow runs, so whatever can refuse the request, an unknown service and a full limiter
     * included, runs first. The slot is freed when the follow ends, however it ends.
     *
     * @param  resource  $slot
     */
    private function ndjsonStream(Dind $dind, string $service, int $lines, ?string $since, $slot): StreamedResponse
    {
        return self::ndjsonResponse(function () use ($dind, $service, $lines, $since, $slot) {
            try {
                $this->followLogs($dind, $service, $lines, $since);
            } finally {
                LogStreamLimiter::release($slot);
            }
        });
    }

    /** Streams the service's log lines and heartbeats, ending with a finish frame unless the client left. */
    private function followLogs(Dind $dind, string $service, int $lines, ?string $since): void
    {
        $this->dropOutputBuffers();
        try {
            $dind->followServiceLogs(
                $service,
                $lines,
                $since,
                fn (string $line, ?string $ts) => $this->sendOrHangUp(['line' => $line, 'ts' => $ts]),
                fn () => $this->sendOrHangUp(['type' => 'heartbeat']),
            );
        } catch (\RuntimeException $e) {
            if ($this->clientGone) {
                return;
            }
            if (! $e instanceof ProcessTimedOutException) {
                throw $e;
            }
        }
        self::emitFrame(['type' => 'finish']);
    }

    /**
     * PHP learns the client left only when a write fails, so a quiet service gets heartbeats; without
     * them the follow and this worker would wait for the next line, or the full 10 minutes. A closed
     * client unwinds the follow by throwing, which stops its process.
     *
     * @param  array<string, mixed>  $frame
     */
    private function sendOrHangUp(array $frame): void
    {
        self::emitFrame($frame);
        if (connection_aborted()) {
            $this->clientGone = true;
            throw new \RuntimeException('The client closed the log stream.');
        }
    }

    /** @param array<string, mixed> $frame */
    private static function emitFrame(array $frame): void
    {
        echo json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        if (! app()->runningUnitTests()) {
            flush();
        }
    }

    /** Docker reads a negative tail as every line, past MAX_LOG_LINES, and 0 as none. */
    private function validateLogLines(Request $request): int
    {
        $lines = (int) $request->input('lines', 200);
        if ($lines < 1) {
            throw ProblemException::one('lines', 'lines_invalid', 'The lines must be at least 1.', [
                'expected' => self::LOG_LINES_EXPECTED,
                'examples' => ['200', (string) ContainerOperations::MAX_LOG_LINES],
            ]);
        }

        return min($lines, ContainerOperations::MAX_LOG_LINES);
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, ?string>
     */
    private function validateLogTimes(Request $request, array $fields): array
    {
        $out = [];
        $problems = [];
        foreach ($fields as $field) {
            $value = $request->query($field);
            if ($value === null || $value === '') {
                $out[$field] = null;

                continue;
            }
            if (! is_string($value) || ! LogTime::isValid($value)) {
                $problems[] = [
                    'field' => $field,
                    'code' => $field.'_invalid',
                    'message' => "The {$field} must be ".self::LOG_TIME_EXPECTED.'.',
                    'expected' => self::LOG_TIME_EXPECTED,
                    'examples' => ['10m', '2026-10-03T12:00:00Z'],
                ];

                continue;
            }
            $out[$field] = $value;
        }
        if ($problems !== []) {
            throw ProblemException::of($problems);
        }

        return $out;
    }
}
