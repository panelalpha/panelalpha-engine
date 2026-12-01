<?php

namespace App\Http\Controllers\User\Pgsql;

use App\Http\Controllers\Controller;
use App\Http\Requests\PgsqlPrivilegesUpdateRequest;
use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System\Services\Pgsql\ProjectUsers;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class PrivilegesController extends Controller
{
    public function __construct(
        private readonly ProjectUsers $users,
    ) {}

    #[OA\Get(
        path: '/projects/{username}/pgsql/privileges/{dbuser}/{dbname}',
        summary: 'Get PostgreSQL privileges for a user on a database',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Privileges'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Privileges data', content: new OA\JsonContent(ref: '#/components/schemas/PgsqlPrivileges')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $username, string $dbuser, string $dbname): JsonResponse
    {
        $user = $this->projectOr404($username);
        [$row, $db] = $this->pairOr404($user, $dbuser, $dbname);

        return new JsonResponse(['data' => $this->users->privilegesOn($row, $db)]);
    }

    #[OA\Put(
        path: '/projects/{username}/pgsql/privileges/{dbuser}/{dbname}',
        summary: 'Update PostgreSQL privileges for a user on a database',
        description: 'Replaces what the user may do in the database. `ALL PRIVILEGES` makes the user act as the '
            .'database\'s owner: it can create, change and drop anything there, and what it creates belongs to the '
            .'database, so every other user with ALL PRIVILEGES can use it too. Anything less is a comma-separated '
            .'list of SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER and TEMPORARY, applied to every '
            .'table and sequence of the `public` schema, including tables created there later.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Privileges'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['privileges'],
            properties: [new OA\Property(property: 'privileges', type: 'string', example: 'ALL PRIVILEGES')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Privileges updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(string $username, string $dbuser, string $dbname, PgsqlPrivilegesUpdateRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        [$row, $db] = $this->pairOr404($user, $dbuser, $dbname);

        /** @var array{privileges: string} $params */
        $params = $request->validated();

        $this->users->setPrivileges($row, $db, $params['privileges']);

        return new JsonResponse(['success' => true]);
    }

    #[OA\Delete(
        path: '/projects/{username}/pgsql/privileges/{dbuser}/{dbname}',
        summary: 'Revoke all PostgreSQL privileges for a user on a database',
        description: 'The privileges go and the user\'s queries on that database start failing until they are granted '
            .'again; they are not kept. This cannot be undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Privileges'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Privileges revoked', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(string $username, string $dbuser, string $dbname): JsonResponse
    {
        $user = $this->projectOr404($username);
        [$row, $db] = $this->pairOr404($user, $dbuser, $dbname);

        $this->users->revokePrivileges($row, $db);

        return new JsonResponse(['success' => true]);
    }

    /** @return array{0: PgsqlUser, 1: PgsqlDatabase} */
    private function pairOr404(User $user, string $dbuser, string $dbname): array
    {
        /** @var ?PgsqlUser $row */
        $row = $user->pgsqlUsers()->getQuery()->where('user', $user->qualifyPgsqlName($dbuser))->first();
        /** @var ?PgsqlDatabase $db */
        $db = $user->pgsqlDatabases()->getQuery()->where('database', $user->qualifyPgsqlName($dbname))->first();
        if (! $row || ! $db) {
            abort(404, 'Not found');
        }

        return [$row, $db];
    }
}
