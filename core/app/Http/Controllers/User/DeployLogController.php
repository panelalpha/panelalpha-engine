<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Concerns\ReadsDeployLogs;
use App\Http\Controllers\Controller;
use App\Http\Requests\DeployCancelRequest;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployStatus;
use App\Lib\Deploy\DeployLog\DeployTimings;
use App\Lib\Deploy\Plan\PlanSettlement;
use App\Lib\Findings\Hints\FindingPresenter;
use App\Lib\Task\ProcessTreeKiller;
use App\Lib\Task\TaskCanceller;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;

class DeployLogController extends Controller
{
    use ReadsDeployLogs;

    /** The smallest page `max_bytes` asks for: below it a page cannot hold an ordinary log line. */
    public const MIN_PAGE_BYTES = 1024;

    #[OA\Get(
        path: '/projects/{username}/deploy-log',
        summary: 'Poll the deploy log (JSON-lines) from a byte-like line offset',
        description: 'Returns a page of lines from `offset`. While `more` is true there are lines after this '
            .'page: ask again with `offset` set to `next_offset`. `max_bytes` bounds a page by size as well '
            .'as by line count.'
            ."\n\n"
            .'When the latest deploy failed and PanelAlpha monitoring knows how to fix that failure, '
            .'`problem` carries the fix (title, body_why, body_fix, fixed_in_version, ...); otherwise it is null.'
            ."\n\n"
            .'A deploy that serves with something wrong finishes `partial`: `error` stays null and `warnings` lists each '
            .'finding (`code`, `message`, its facts) with the `hints` that resolve it, one per surface: `rest`, `mcp`, `cli`. '
            .'A failed deploy has `error` and `failure`, the same sentence as a finding: a refusal\'s code, the rule that '
            .'explains the failure, or `deploy_failed`.'
            ."\n\n"
            .'A container project created without a source is `waiting`: its first deploy set the account up and waits for '
            .'files. Nothing runs and nothing failed; the deploy that brings the files opens a log of its own.'
            ."\n\n"
            .'Once a deploy that prepared the project from its files has finished, `plan` holds what it planned at '
            .'detection (`planned`), what it ended up doing (`actual`: recipe, package manager, build path, serve mode, '
            .'output folder, start command, port, workload and worker services) and each difference as a `corrections` '
            .'entry (`kind`, `planned`, `actual`); `corrections` is empty for a deploy that went as planned. Null otherwise.',
        x: ['mcp-description' => 'A page of the latest deploy log from `offset`. While `more` is true, call again '
            .'with `next_offset`. `problem` carries the fix when a failed deploy is a known failure. A `partial` deploy '
            .'lists `warnings` and a failed one a `failure`; a hint with `type: mcp` is the tool call that resolves one. '
            .'`waiting`: a container project created without a source waits for its files; nothing runs and nothing failed.'],
        security: [['bearerAuth' => []]],
        tags: ['Deploy'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'offset', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 0, minimum: 0)),
            new OA\Parameter(
                name: 'max_bytes',
                in: 'query',
                required: false,
                description: 'Upper bound on the log text in one page, at least 1024. Omitted: up to 2000 lines, whatever their size.',
                schema: new OA\Schema(type: 'integer', minimum: 1024),
                x: ['mcp-default' => '49152', 'mcp-description' => 'Page size in bytes, at least 1024.'],
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deploy log chunk', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 422, description: 'A negative `offset`, or a `max_bytes` below 1024', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $username, Request $request): JsonResponse
    {
        $this->deployLogProject($username);

        // Refused as the schema declares them, as every other paged read does, not quietly read as another value.
        $request->validate([
            'offset' => 'sometimes|nullable|integer|min:0',
            'max_bytes' => 'sometimes|nullable|integer|min:'.self::MIN_PAGE_BYTES,
        ]);
        $offset = (int) $request->query('offset', 0);
        $maxBytes = $request->filled('max_bytes') ? (int) $request->query('max_bytes') : null;

        $logger = DeployLogger::current($username);
        if ($logger === null) {
            return new JsonResponse(['data' => self::NO_DEPLOY]);
        }

        $latest = $logger->readLatest();
        $read = $logger->read($offset, maxBytes: $maxBytes);
        $wantsBuild = $this->wantsBuildTimings($latest, $request);

        return new JsonResponse(['data' => [
            'id' => $latest['id'] ?? null,
            'status' => $latest['status'] ?? 'none',
            'stage' => $latest['stage'] ?? null,
            'stages' => $latest['stages'] ?? [],
            'lines' => $read['lines'],
            'next_offset' => $read['next_offset'],
            'more' => $read['more'],
            'error' => DeployStatus::errorOf($latest ?? []),
            'warnings' => FindingPresenter::present(DeployStatus::warningsOf($latest ?? []), $username),
            'failure' => FindingPresenter::presentOne(DeployStatus::failureOf($latest ?? []), $username),
            'started_at' => $latest['started_at'] ?? null,
            'finished_at' => $latest['finished_at'] ?? null,
            'timings' => DeployTimings::summarize(
                is_array($latest) ? $latest : [],
                $wantsBuild ? $logger->entries() : []
            ),
            'problem' => $latest['problem'] ?? null,
            'plan' => $latest[PlanSettlement::LATEST_KEY] ?? null,
        ]]);
    }

    /** The deploy log of a project that has never deployed. */
    private const NO_DEPLOY = [
        'id' => null,
        'status' => 'none',
        'stage' => null,
        'stages' => [],
        'lines' => [],
        'next_offset' => 0,
        'more' => false,
        'error' => null,
        'warnings' => [],
        'failure' => null,
        'started_at' => null,
        'finished_at' => null,
        'timings' => null,
        'problem' => null,
        'plan' => null,
    ];

    /**
     * Stage durations come from latest.json and cost nothing; the build breakdown re-reads the whole log,
     * so it is computed only once the deploy has stopped or when asked for, keeping polling cheap.
     *
     * @param  array<string, mixed>|null  $latest
     */
    private function wantsBuildTimings(?array $latest, Request $request): bool
    {
        $finished = ($latest['finished_at'] ?? null) !== null;

        return $finished || $request->boolean('build_timings');
    }

    #[OA\Post(
        path: '/projects/{username}/deploy-cancel',
        summary: 'Cancel a running or queued deploy: mark cancelled, kill the subprocess tree, clean up',
        description: 'A deploy still waiting in the queue has no process yet: its task is cancelled, and the answer names it in `task_id`. '
            .'Container projects only (`template: dind`); a PHP hosting project answers 422 with the code `'.DeployCancelRequest::CONTAINER_ONLY.'`.',
        security: [['bearerAuth' => []]],
        tags: ['Deploy'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deploy cancellation requested', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 409, description: 'No running or queued deploy, or the deploy has already moved the site to its new version (`code`: `deploy_traffic_moved`)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'message', type: 'string')],
            )),
            new OA\Response(response: 422, description: 'The project is not a container project', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function cancel(string $username, DeployCancelRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);

        $result = DeployLogger::requestCancel($username);
        if (isset($result[DeployLogger::TRAFFIC_MOVED])) {
            return new JsonResponse([
                'message' => 'The deploy has already moved the site to the new version, so it can no longer be cancelled. '
                    .'Deploy the previous version again to go back.',
                'code' => 'deploy_traffic_moved',
            ], 409);
        }
        if (! $result['cancelled']) {
            return $this->cancelQueuedDeploy($username);
        }

        if ($result['pid'] !== null) {
            (new ProcessTreeKiller(new System))->kill($result['pid']);
        }

        $this->tearDownHalfStartedApp($user, $username);

        return new JsonResponse(['data' => ['cancelled' => true]]);
    }

    /** A deploy waiting in the queue has opened no log yet, so it is cancelled by its task. */
    private function cancelQueuedDeploy(string $username): JsonResponse
    {
        $task = Task::query()
            ->where('username', $username)
            ->whereIn('job_type', Task::DEPLOY_JOB_TYPES)
            ->where('status', Task::STATUS_QUEUED)
            ->orderByDesc('id')
            ->first();

        if (! $task instanceof Task) {
            return $this->cancelCreateBeforeItsLog($username);
        }

        if (! (new TaskCanceller(new ProcessTreeKiller(new System)))->withdrawQueued($task)) {
            return new JsonResponse(['message' => "Deploy task {$task->id} has just started; cancel it again."], 409);
        }

        return new JsonResponse(['data' => ['cancelled' => true, 'task_id' => $task->id]]);
    }

    /**
     * A create its worker took opens its log only after a wait (a delete holding the account's lock). A cancel meanwhile
     * lands on its task, and the job stops once its log is open, before it sets anything up ({@see DeployProject}). A log
     * opened as this runs is cancelled by the second request.
     */
    private function cancelCreateBeforeItsLog(string $username): JsonResponse
    {
        $task = Task::query()
            ->where('username', $username)
            ->where('job_type', DeployProject::class)
            ->where('status', Task::STATUS_RUNNING)
            ->orderByDesc('id')
            ->first();

        if (! $task instanceof Task || $task->detailText('deploy_id') !== null || ! $task->markCancelled()) {
            return new JsonResponse(['message' => 'No running or queued deploy to cancel'], 409);
        }
        DeployLogger::requestCancel($username);

        return new JsonResponse(['data' => ['cancelled' => true, 'task_id' => $task->id]]);
    }

    /**
     * Best-effort teardown of the half-started app stack. It never destroys the account: the same
     * endpoint cancels a rebuild of a live application, and rolling back a failed creation is UserController's job.
     */
    private function tearDownHalfStartedApp(User $user, string $username): void
    {
        try {
            $user->project()->cancelRunningDeploy();
        } catch (\Exception $e) {
            Log::warning("Deploy cancel cleanup failed for {$username}: {$e->getMessage()}");
        }
    }
}
