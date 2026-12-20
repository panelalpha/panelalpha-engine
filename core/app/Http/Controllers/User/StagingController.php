<?php

namespace App\Http\Controllers\User;

use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectPushDiffRequest;
use App\Http\Requests\ProjectPushRequest;
use App\Http\Requests\ProjectStagingRequest;
use App\Http\Resources\PushDiffResource;
use App\Http\Resources\UserResource;
use App\Jobs\CreateStaging;
use App\Jobs\PushState;
use App\Lib\Domains\CopyDomain;
use App\Lib\Helper;
use App\Lib\Host\ProjectMemory;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectNameRefusal;
use App\Lib\Project\ProjectRebuild;
use App\Models\Task;
use App\Models\User;
use App\OpenApi\ApiDefinitions;
use App\System;
use App\System\Projects;
use App\System\Services\Mysql\TableDiff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class StagingController extends Controller
{
    #[OA\Post(
        path: '/projects/{username}/staging',
        description: 'Creates a pending staging project linked to the live source via `staging`, '
            .'then copies files and volume data asynchronously. Source and destination must use the same '
            .'project template (e.g. dind). Returns HTTP 202 with the destination project; poll '
            .'`GET /projects/{dest}` until `async_status.staging` is `completed` or `failed`. '
            .'Addon domains, subdomains and main-domain aliases other than its `www.` are not copied, since a name '
            .'belongs to one project; the Task\'s `details.warnings` names them. The main domain\'s redirect is copied. '
            .'An anonymous volume (an image\'s own VOLUME the compose file does not name) is not copied: '
            .'the Task\'s `details.warnings` names each one that held data. '
            .'A suspended project is refused with 409 `project_suspended`: its staging copy would serve the suspended site. '
            .'CLI equivalent: `php artisan project:staging`.',
        summary: 'Create a linked staging mirror of a live project',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'new_username', type: 'string', nullable: true),
                new OA\Property(property: 'domain', type: 'string', nullable: true),
                new OA\Property(
                    property: 'copy_databases',
                    description: 'Copy the source project\'s MySQL and PostgreSQL databases under the destination prefix. Defaults to true. '
                        .'A classic WordPress site cannot be copied without them: false is refused with 422 '
                        .'`wordpress_copy_needs_databases` before anything is copied.',
                    type: 'boolean',
                    nullable: true,
                ),
            ],
        )),
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 202, description: 'Staging creation accepted', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OUT_OF_SCOPE_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: ApiDefinitions::BUSY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function staging(string $username, ProjectStagingRequest $request): JsonResponse
    {
        $source = $this->projectOr404($username);

        try {
            Projects::assertIdle($source);
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 409) {
                abort(new JsonResponse(['message' => $e->getMessage()], 409));
            }
            throw $e;
        }

        /** @var array{new_username?: ?string, domain?: ?string, copy_databases?: ?bool} $params */
        $params = $request->validated();
        $system = new System;
        $copyDatabases = $params['copy_databases'] ?? true;

        $newUsername = ! empty($params['new_username']) ? $params['new_username'] : null;
        if ($newUsername === null) {
            $newUsername = Helper::generateCloneUsername($source->username);
            if ($newUsername === null) {
                throw ValidationException::withMessages([
                    'new_username' => 'Could not generate an available username for the clone.',
                ]);
            }
        }

        $refusal = ProjectNameRefusal::messageFor($newUsername, $system);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['new_username' => $refusal]);
        }

        $destDomain = CopyDomain::forStaging($source->domain, $params['domain'] ?? null);
        if ($destDomain === null) {
            throw ValidationException::withMessages([
                'domain' => 'Could not generate an available staging domain for the clone.',
            ]);
        }

        $domainRefusal = $destDomain->refusal($newUsername, $source);
        if ($domainRefusal !== null) {
            throw ProblemException::one('domain', $domainRefusal['code'], $domainRefusal['message']);
        }

        $probe = User::make([
            'username' => $newUsername,
            'email' => $source->email,
        ]);
        if ($probe->project()->hostingExists()) {
            throw ValidationException::withMessages([
                'new_username' => ProjectNameRefusal::heldOnHost($newUsername, $system),
            ]);
        }

        // A staging copy keeps the source's memory limit, at most this host's, which must still fit its kind.
        ProjectMemory::assertCopyFits($source->getMemoryLimit(), Projects::isDind($source));

        Projects::assertDatabaseNamesFit($source, $newUsername.'_');
        $system->projects()->assertCopiedDatabaseNamesFree($source, $newUsername.'_', $copyDatabases);

        // Checked again and started under the source's lock: of two staging copies sent at once only one is made.
        [$dest, $task] = $this->startStagingWhileIdle($source, function () use ($source, $newUsername, $destDomain, $copyDatabases): array {
            try {
                $dest = $source->makePendingStaging($newUsername, $destDomain);
            } catch (UniqueConstraintViolationException $e) {
                // Two creates for one source at once can both pass the has-staging check; the second
                // insert hits the unique `users.staging` and gets the same 422 as a create sent after
                // the first one's staging exists.
                $problems = Projects::createProblems($source);
                if ($problems === []) {
                    throw ProjectCopier::takenMeanwhile($e, $newUsername);
                }
                throw ProblemException::of($problems);
            }

            // The destination account is deleted on a failed copy (see
            // CreateStaging::failed()), so this task is the only record of the
            // failure that survives -- without it, project_get 404s and there
            // is nothing left anywhere to explain why.
            $task = Task::start(
                jobType: CreateStaging::class,
                queue: 'default',
                username: $dest->username,
                details: [
                    'source' => $source->username,
                    'dest' => $dest->username,
                    'domain' => $dest->domain,
                    'action' => 'staging',
                    'copy_databases' => $copyDatabases,
                ],
            );
            CreateStaging::dispatch($dest->username, (int) $dest->getKey(), $copyDatabases)->attachTask($task);

            return [$dest, $task];
        });

        return (new UserResource($dest->loadMissing(['liveUser', 'stagingUser'])))
            ->additional(['task_id' => $task->id])
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Post(
        path: '/projects/{username}/push',
        description: 'Copies application state from the source to a paired live or staging project '
            .'(the pair is linked by `staging`), then swaps it in asynchronously. Source and destination '
            .'must use the same project template. `tables` is only accepted for a classic project with '
            .'`databases` true: it copies just the named source tables and leaves the target\'s other '
            .'tables alone. Returns HTTP 202 with the target project and a `task_id`; '
            .'poll `GET /tasks/{task_id}` for the push Task, or `GET /projects/{target}` until '
            .'`async_status.push` is `completed` or `failed`. '
            .'An anonymous volume (an image\'s own VOLUME the compose file does not name) is not pushed: '
            .'the Task\'s `details.warnings` names each one that held data. '
            .'CLI equivalent: `php artisan project:push`.',
        summary: 'Push project state to a paired staging or live project',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['target'],
            properties: [
                new OA\Property(property: 'target', type: 'string'),
                new OA\Property(
                    property: 'files',
                    description: 'Replace the target home directory with the source files, and the target\'s deploy settings '
                        .'(strategy, image, commit) with the source\'s. Defaults to true.',
                    type: 'boolean',
                    nullable: true,
                ),
                new OA\Property(
                    property: 'databases',
                    description: 'Replace the target MySQL and PostgreSQL databases with the source data. Defaults to true. On a container '
                        .'project that is the application database the engine made, plus the data volumes when `files` is '
                        .'true too; on PHP hosting, every MySQL database of the source. With `files` false and no such '
                        .'database on the source, the push is refused (nothing_to_push).',
                    type: 'boolean',
                    nullable: true,
                ),
                new OA\Property(
                    property: 'tables',
                    description: 'Replace only these source tables, leaving the target\'s other tables untouched. Only valid for a classic project with `databases` true. Each item is an object with `database`, a source MySQL database, and `name`, the table in it; PostgreSQL databases are left as they are.',
                    type: 'array',
                    maxItems: 500,
                    minItems: 1,
                    nullable: true,
                    items: new OA\Items(
                        required: ['database', 'name'],
                        properties: [
                            new OA\Property(property: 'database', type: 'string', example: 'johndoe_wp'),
                            new OA\Property(property: 'name', type: 'string', example: 'wp_posts'),
                        ],
                        type: 'object',
                    ),
                ),
            ],
        )),
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 202, description: 'Push accepted', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: ApiDefinitions::BUSY_RESPONSE.', or a database rename of either project is in progress. '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function push(string $username, ProjectPushRequest $request): JsonResponse
    {
        $from = $this->projectOr404($username);

        /** @var array{target: string, files?: ?bool, databases?: ?bool, tables?: ?array<int, array{database: string, name: string}>} */
        $params = $request->validated();
        $to = $this->projectOr404($params['target']);
        $files = $params['files'] ?? true;
        $databases = $params['databases'] ?? true;
        $tables = $params['tables'] ?? null;

        try {
            Projects::assertPushIdle($from, $to);
            // Checked again and started under both projects' locks: of two pushes sent at once only one is queued.
            $task = app(ProjectRebuild::class)->whileBothIdle($from, $to, fn (): Task => DB::transaction(function () use ($from, $to, $files, $databases, $tables): Task {
                Projects::assertPushIdle($from->refresh(), $to->refresh());

                $to->mergeAsyncStatus([
                    'push' => 'running',
                    'source' => 'api',
                ]);
                $to->setDetails(['error' => null]);
                $to->save();

                $task = Task::start(
                    jobType: PushState::class,
                    queue: 'default',
                    username: $to->username,
                    details: [
                        'action' => 'push',
                        'source' => $from->username,
                        'target' => $to->username,
                        'files' => $files,
                        'databases' => $databases,
                        'tables' => $tables,
                    ],
                );
                PushState::dispatch($from->username, $to->username, $files, $databases, $tables)->attachTask($task);

                return $task;
            }));
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 409) {
                abort(new JsonResponse(['message' => $e->getMessage()], 409));
            }
            throw $e;
        }

        return (new UserResource($to->loadMissing(['liveUser', 'stagingUser'])))
            ->additional(['task_id' => $task->id])
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Get(
        path: '/projects/{username}/push/diff',
        description: 'Compares the source project\'s database tables with the paired target\'s, mapping each '
            .'source database onto the target prefix. Structure is `SHOW CREATE TABLE`; data is '
            .'`CHECKSUM TABLE`. Only classic projects have copied databases, so a DinD or git project is '
            .'refused. Read-only: nothing is copied. The names are the source project\'s, ready to send '
            .'back as the `tables` of a push. Between WordPress sites a copy or push writes the target\'s own '
            .'address into the tables it copies, so their checksums never match; a table is not listed while both '
            .'its checksums are still those the last staging copy or push between the pair left. A write to it on '
            .'either side since then lists it again.',
        summary: 'List the database tables that differ between a project and its push target',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'target', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Table differences', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/PushDiff')],
            )),
            new OA\Response(response: 403, description: ApiDefinitions::OUT_OF_SCOPE_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function pushDiff(string $username, ProjectPushDiffRequest $request): PushDiffResource
    {
        $from = $this->projectOr404($username);

        /** @var array{target: string} $params */
        $params = $request->validated();
        $to = $this->projectOr404($params['target']);

        $diff = (new TableDiff(app(System::class)->mysql()))->between($from, $to);

        return new PushDiffResource($diff);
    }

    /**
     * $start under the source's queue lock, once the source is still idle and still has no staging: the checks before
     * it answer early without the lock, and a staging copy sent beside this one has made its row by now.
     *
     * @template T
     *
     * @param  callable(): T  $start
     * @return T
     */
    private function startStagingWhileIdle(User $source, callable $start): mixed
    {
        try {
            return app(ProjectRebuild::class)->whileIdle($source, function () use ($source, $start): mixed {
                Projects::assertIdle($source->refresh());
                if ($source->stagingUser()->exists()) {
                    throw ProblemException::one('project', 'project_has_staging', 'Project already has a staging.');
                }

                return $start();
            });
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 409) {
                abort(new JsonResponse(['message' => $e->getMessage()], 409));
            }
            throw $e;
        }
    }
}
