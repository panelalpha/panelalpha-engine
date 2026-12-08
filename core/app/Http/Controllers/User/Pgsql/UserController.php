<?php

namespace App\Http\Controllers\User\Pgsql;

use App\Http\Controllers\Controller;
use App\Http\Requests\PgsqlUserChangePasswordRequest;
use App\Http\Requests\PgsqlUserRenameRequest;
use App\Http\Requests\PgsqlUserStoreRequest;
use App\Http\Resources\PgsqlUserCollection;
use App\Http\Resources\PgsqlUserResource;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System\Services\Pgsql\ProjectUsers;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class UserController extends Controller
{
    public function __construct(
        private readonly ProjectUsers $users,
    ) {}

    #[OA\Get(
        path: '/projects/{username}/pgsql/users',
        summary: 'List PostgreSQL users of a project',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Users'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of users', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/PgsqlUser'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(string $username): PgsqlUserCollection
    {
        $user = $this->projectOr404($username);

        return new PgsqlUserCollection($this->users->withDatabases($user));
    }

    #[OA\Get(
        path: '/projects/{username}/pgsql/users/{dbuser}',
        summary: 'Get a PostgreSQL user',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'User details', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $username, string $dbuser): PgsqlUserResource
    {
        $user = $this->projectOr404($username);

        return new PgsqlUserResource($this->pgsqlUserOr404($user, $dbuser));
    }

    #[OA\Post(
        path: '/projects/{username}/pgsql/users',
        summary: 'Create a PostgreSQL user',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Users'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'dbuser1'),
                new OA\Property(property: 'password', type: 'string', format: 'password', example: 'SecureP@ss1'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'User created', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlUser')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(string $username, PgsqlUserStoreRequest $request): PgsqlUserResource
    {
        $user = $this->projectOr404($username);

        /** @var array{name: string, password: string} $params */
        $params = $request->validated();

        return new PgsqlUserResource($this->users->create($user, $params['name'], $params['password']));
    }

    #[OA\Delete(
        path: '/projects/{username}/pgsql/users/{dbuser}',
        summary: 'Delete a PostgreSQL user',
        description: 'Drops the user and its privileges; its password stops working at once and this cannot be undone. '
            .'Anything it still owns in the project\'s databases is handed to the database it is in, so no table goes with '
            .'it. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'User deleted', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(string $username, string $dbuser): PgsqlUserResource
    {
        $user = $this->projectOr404($username);
        $row = $this->pgsqlUserOr404($user, $dbuser);

        $this->users->delete($user, $row);

        return new PgsqlUserResource($row);
    }

    #[OA\Put(
        path: '/projects/{username}/pgsql/users/{dbuser}/rename',
        summary: 'Rename a PostgreSQL user',
        description: 'Renames the user in place; its password and privileges stay as they were. Open sessions keep running under the old name until they reconnect.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name'],
            properties: [new OA\Property(property: 'name', type: 'string', example: 'newname')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'User renamed', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function rename(string $username, string $dbuser, PgsqlUserRenameRequest $request): PgsqlUserResource
    {
        $user = $this->projectOr404($username);
        $row = $this->pgsqlUserOr404($user, $dbuser);

        /** @var array{name: string} $params */
        $params = $request->validated();
        $this->users->rename($user, $row, $params['name']);

        return new PgsqlUserResource($row);
    }

    #[OA\Put(
        path: '/projects/{username}/pgsql/users/{dbuser}/change-password',
        summary: 'Change a PostgreSQL user password',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['password'],
            properties: [new OA\Property(property: 'password', type: 'string', format: 'password', example: 'NewSecureP@ss1')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Password changed', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function changePassword(string $username, string $dbuser, PgsqlUserChangePasswordRequest $request): PgsqlUserResource
    {
        $user = $this->projectOr404($username);
        $row = $this->pgsqlUserOr404($user, $dbuser);

        /** @var array{password: string} $params */
        $params = $request->validated();

        $this->users->changePassword($row, $params['password']);

        return new PgsqlUserResource($row);
    }

    private function pgsqlUserOr404(User $user, string $dbuser): PgsqlUser
    {
        /** @var ?PgsqlUser $row */
        $row = $user->pgsqlUsers()->getQuery()->where('user', $user->qualifyPgsqlName($dbuser))->first();

        return $row ?? abort(new JsonResponse(['message' => 'PostgreSQL user not found'], 404));
    }
}
