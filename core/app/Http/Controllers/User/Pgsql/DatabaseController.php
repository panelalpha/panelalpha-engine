<?php

namespace App\Http\Controllers\User\Pgsql;

use App\Http\Controllers\Controller;
use App\Http\Requests\PgsqlDatabaseRenameRequest;
use App\Http\Requests\PgsqlDatabaseStoreRequest;
use App\Http\Resources\PgsqlDatabaseCollection;
use App\Http\Resources\PgsqlDatabaseResource;
use App\Http\Resources\TaskResource;
use App\Lib\Limits\CreateLock;
use App\Lib\Project\ProjectDeleter;
use App\Models\PgsqlDatabase;
use App\Models\User;
use App\System\Services\Pgsql\DatabasesLimitReached;
use App\System\Services\Pgsql\ProjectDatabases;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class DatabaseController extends Controller
{
    public function __construct(
        private readonly ProjectDatabases $databases,
    ) {}

    #[OA\Get(
        path: '/projects/{username}/pgsql/databases',
        summary: 'List PostgreSQL databases of a project',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Databases'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of databases', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/PgsqlDatabase'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(string $username): PgsqlDatabaseCollection
    {
        $user = $this->projectOr404($username);

        return new PgsqlDatabaseCollection($this->databases->withSizes($user));
    }

    #[OA\Get(
        path: '/projects/{username}/pgsql/databases/{dbname}',
        summary: 'Get a PostgreSQL database',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Database details', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlDatabase')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $username, string $dbname): PgsqlDatabaseResource
    {
        $user = $this->projectOr404($username);

        return new PgsqlDatabaseResource($this->databaseOr404($user, $dbname));
    }

    #[OA\Post(
        path: '/projects/{username}/pgsql/databases',
        summary: 'Create a PostgreSQL database',
        description: 'Creates the database on the engine\'s shared PostgreSQL server, with the project\'s prefix added '
            .'when the name lacks it. Nobody can connect to it until a user of the project is given privileges on it '
            .'(`pgsql_privileges_set`).',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Databases'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name'],
            properties: [new OA\Property(property: 'name', type: 'string', example: 'app')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Database created', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlDatabase')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(string $username, PgsqlDatabaseStoreRequest $request): PgsqlDatabaseResource
    {
        $user = $this->projectOr404($username);

        /** @var array{name: string} $params */
        $params = $request->validated();
        try {
            // ProjectDatabases::create counts the project's databases; under the lock it counts one sent alongside.
            $db = CreateLock::hold($user, 'pgsql_databases', function () use ($user, $params): PgsqlDatabase {
                ProjectDeleter::assertNotDeleting($user);

                return $this->databases->create($user, $params['name']);
            });
        } catch (DatabasesLimitReached $e) {
            abort(new JsonResponse(['message' => $e->getMessage(), 'error_type' => 'pgsql_databases_limit_reached'], 422));
        }

        return new PgsqlDatabaseResource($db);
    }

    #[OA\Delete(
        path: '/projects/{username}/pgsql/databases/{dbname}',
        summary: 'Delete a PostgreSQL database',
        description: 'Drops the database and every table and row in it, ending any session still connected to it; this '
            .'cannot be undone. The privileges every project user held on it go with it; the users themselves stay. '
            .'Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Database deleted', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlDatabase')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(string $username, string $dbname): PgsqlDatabaseResource
    {
        $user = $this->projectOr404($username);
        $db = $this->databaseOr404($user, $dbname);

        $this->databases->delete($db);

        return new PgsqlDatabaseResource($db);
    }

    #[OA\Put(
        path: '/projects/{username}/pgsql/databases/{dbname}/rename',
        summary: 'Rename a PostgreSQL database',
        description: 'Renames one of a project\'s PostgreSQL databases in place. PostgreSQL refuses to rename a database '
            .'anyone is connected to, so the sessions still open on it are ended first; the application reconnects '
            .'under the new name only once its own configuration names it. Every project user keeps the privileges '
            .'it had. Refuses a name another database of the project already uses. Returns HTTP 202 with the rename '
            .'Task; poll `GET /tasks/{id}`.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name'],
            properties: [new OA\Property(property: 'name', type: 'string', example: 'newname')],
        )),
        responses: [
            new OA\Response(response: 202, description: 'Rename accepted; `data` is the task to follow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project or database not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Project busy with another job, or PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function rename(string $username, string $dbname, PgsqlDatabaseRenameRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        $db = $this->databaseOr404($user, $dbname);

        /** @var array{name: string} $params */
        $params = $request->validated();
        $task = $this->databases->queueRename($user, $db, $params['name']);

        return TaskResource::make($task)->response()->setStatusCode(202);
    }

    private function databaseOr404(User $user, string $dbname): PgsqlDatabase
    {
        /** @var ?PgsqlDatabase $db */
        $db = $user->pgsqlDatabases()->getQuery()->where('database', $user->qualifyPgsqlName($dbname))->first();

        return $db ?? abort(new JsonResponse(['message' => 'PostgreSQL database not found'], 404));
    }
}
