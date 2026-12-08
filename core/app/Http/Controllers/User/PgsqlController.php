<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\System\Services\Pgsql;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class PgsqlController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/pgsql/server-info',
        summary: 'Get PostgreSQL server connection info',
        description: 'The host and port an application of the project connects to. The host name resolves inside the '
            .'project\'s applications only, where every deploy pins it.',
        security: [['bearerAuth' => []]],
        tags: ['PostgreSQL Server'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Server info', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'object', properties: [
                        new OA\Property(property: 'host', type: 'string'),
                        new OA\Property(property: 'port', type: 'string'),
                    ]),
                ],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'PostgreSQL is not enabled on this engine (`pgsql_not_enabled`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function serverInfo(string $username): JsonResponse
    {
        $this->projectOr404($username);

        return new JsonResponse(['data' => [
            'host' => Pgsql::hostname(),
            'port' => Pgsql::PORT,
        ]]);
    }
}
