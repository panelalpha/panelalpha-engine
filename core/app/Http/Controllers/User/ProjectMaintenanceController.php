<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectMaintenanceUpdateRequest;
use App\Http\Resources\MaintenanceResource;
use App\System\Project\MaintenanceMode;
use OpenApi\Attributes as OA;

class ProjectMaintenanceController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/maintenance',
        summary: 'Read a project\'s maintenance mode',
        description: 'Returns the maintenance window of a project: whether nginx-proxy answers 503 for its domains, the page, Retry-After, bypass addresses and end time. The application keeps running behind it.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Maintenance state', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'object', properties: [
                        new OA\Property(property: 'enabled', type: 'boolean'),
                        new OA\Property(property: 'page_html', type: 'string', nullable: true),
                        new OA\Property(property: 'retry_after_seconds', type: 'integer'),
                        new OA\Property(property: 'bypass_ips', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'has_bypass_cookie', type: 'boolean'),
                        new OA\Property(property: 'started_at', type: 'string', nullable: true),
                        new OA\Property(property: 'ends_at', type: 'string', nullable: true),
                    ]),
                ],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $username): MaintenanceResource
    {
        return new MaintenanceResource($this->projectOr404($username));
    }

    #[OA\Put(
        path: '/projects/{username}/maintenance',
        summary: 'Turn a project\'s maintenance mode on or update it',
        description: 'nginx-proxy answers 503 with the page for every domain; the project keeps running. A suspended project shows the suspension page instead. `ends_at` makes a scheduled minute turn it off. `bypass_ips` and the bypass cookie let the owner through. A project-scoped token may call this for its own project. It needs nginx-proxy in front of the site: behind a customer\'s edge server only a Docker project can, and a PHP site answers 409. `bypass_cookie` and `bypass_url` are returned by this call; rotate the cookie with `rotate_bypass_token`.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'enabled', type: 'boolean', description: 'Omitted: true. False turns maintenance off.'),
                    new OA\Property(property: 'page_html', type: 'string', nullable: true, maxLength: MaintenanceMode::MAX_PAGE_BYTES, description: 'Static HTML page. Omitted or null: the engine page.'),
                    new OA\Property(property: 'retry_after_seconds', type: 'integer', minimum: MaintenanceMode::MIN_RETRY_AFTER, maximum: MaintenanceMode::MAX_RETRY_AFTER, description: 'Value of the Retry-After header. Omitted: 3600 on the first call, unchanged afterwards.'),
                    new OA\Property(property: 'bypass_ips', type: 'array', items: new OA\Items(type: 'string'), description: 'IP addresses or CIDR ranges allowed through. `0.0.0.0/0` and `::/0` are refused.'),
                    new OA\Property(property: 'ends_at', type: 'string', format: 'date-time', nullable: true, description: 'ISO 8601 time at which maintenance ends. Must be in the future.'),
                    new OA\Property(property: 'rotate_bypass_token', type: 'boolean', description: 'Issue a new bypass cookie and invalidate the previous one.'),
                ],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Maintenance state; bypass_cookie and bypass_url when the cookie was issued', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'object', properties: [
                        new OA\Property(property: 'enabled', type: 'boolean'),
                        new OA\Property(property: 'page_html', type: 'string', nullable: true),
                        new OA\Property(property: 'retry_after_seconds', type: 'integer'),
                        new OA\Property(property: 'bypass_ips', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'has_bypass_cookie', type: 'boolean'),
                        new OA\Property(property: 'started_at', type: 'string', nullable: true),
                        new OA\Property(property: 'ends_at', type: 'string', nullable: true),
                    ]),
                    new OA\Property(property: 'bypass_cookie', type: 'string', nullable: true),
                    new OA\Property(property: 'bypass_url', type: 'string', nullable: true),
                    new OA\Property(property: 'reload_pending', type: 'boolean'),
                ],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'nginx-proxy is not in front of the site, or another change of the project\'s site protection is still running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(string $username, ProjectMaintenanceUpdateRequest $request): MaintenanceResource
    {
        $user = $this->projectOr404($username);

        $reloaded = MaintenanceMode::enable($user, $request->validated());

        return (new MaintenanceResource($user->refresh()))->additional([
            'bypass_cookie' => MaintenanceMode::cookieValue($user),
            'bypass_url' => MaintenanceMode::bypassUrl($user),
            'reload_pending' => ! $reloaded,
        ]);
    }

    #[OA\Delete(
        path: '/projects/{username}/maintenance',
        summary: 'Turn a project\'s maintenance mode off',
        description: 'Opens the sites again and rebuilds the project\'s vhosts. A project that is not in maintenance answers with its current state and changes nothing. '
            .'The custom page, the bypass addresses and the bypass cookie go and are not kept, so turning it on again starts from the engine page; this cannot be '
            .'undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Maintenance state', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'object', properties: [
                        new OA\Property(property: 'enabled', type: 'boolean'),
                        new OA\Property(property: 'page_html', type: 'string', nullable: true),
                        new OA\Property(property: 'retry_after_seconds', type: 'integer'),
                        new OA\Property(property: 'bypass_ips', type: 'array', items: new OA\Items(type: 'string')),
                        new OA\Property(property: 'has_bypass_cookie', type: 'boolean'),
                        new OA\Property(property: 'started_at', type: 'string', nullable: true),
                        new OA\Property(property: 'ends_at', type: 'string', nullable: true),
                    ]),
                    new OA\Property(property: 'reload_pending', type: 'boolean'),
                ],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of the project\'s site protection is still running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function destroy(string $username): MaintenanceResource
    {
        $user = $this->projectOr404($username);

        $reloaded = MaintenanceMode::disable($user);

        return (new MaintenanceResource($user->refresh()))->additional([
            'reload_pending' => ! $reloaded,
        ]);
    }
}
