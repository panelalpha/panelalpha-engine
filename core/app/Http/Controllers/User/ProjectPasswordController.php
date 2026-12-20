<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectPasswordSetRequest;
use App\Http\Resources\UserResource;
use App\System\Project\SitePasswordProtection;
use OpenApi\Attributes as OA;

class ProjectPasswordController extends Controller
{
    #[OA\Put(
        path: '/projects/{username}/password',
        summary: 'Set site password protection for a project',
        description: 'Protects all domains of the project (nginx-proxy). With `site_username`, Basic Auth and the password form need that username and the password; without it any username passes and only the password matters, and a username set before is removed. Host-wide UX is SITE_PASSWORD_AUTH_MODE=custom|basic.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['password'],
                properties: [
                    new OA\Property(property: 'password', type: 'string', minLength: 1, description: 'Site password, without a NUL byte, at most 72 bytes: the check reads no further, so a longer one is refused rather than cut.', example: 's3cret'),
                    new OA\Property(property: 'site_username', type: 'string', minLength: 1, maxLength: 64, nullable: true, description: 'The username visitors must give, without a colon, control characters or spaces around it; used as sent. Omit it to accept any username.', example: 'client'),
                ],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password set', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of the project\'s site protection is still being applied: problems code `site_password_busy`; or the webserver in front of the site does not apply site passwords (a PHP hosting project behind an edge server): problems code `site_password_not_enforced`', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(string $username, ProjectPasswordSetRequest $request): UserResource
    {
        $user = $this->projectOr404($username);

        $siteUsername = $request->validated('site_username');
        SitePasswordProtection::set($user, (string) $request->validated('password'), is_string($siteUsername) && $siteUsername !== '' ? $siteUsername : null);
        $user->refresh();

        return new UserResource($user);
    }

    #[OA\Delete(
        path: '/projects/{username}/password',
        summary: 'Remove site password protection from a project',
        description: 'The stored password goes and is not kept, so the site answers anyone who reaches it; this cannot be '
            .'undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Password removed', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of the project\'s site protection is still being applied: problems code `site_password_busy`', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
        ],
    )]
    public function destroy(string $username): UserResource
    {
        $user = $this->projectOr404($username);

        SitePasswordProtection::unset($user);
        $user->refresh();

        return new UserResource($user);
    }
}
