<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\SftpAccountStoreRequest;
use App\Http\Requests\SftpAccountUpdateRequest;
use App\Http\Resources\SftpAccountCollection;
use App\Http\Resources\SftpAccountResource;
use App\Models\SftpAccount;
use App\Models\User;
use App\System;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;

class SftpAccountController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/sftp-accounts',
        summary: 'List SFTP accounts for a user',
        security: [['bearerAuth' => []]],
        tags: ['SFTP Accounts'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of SFTP accounts', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/SftpAccount'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function index(string $username): SftpAccountCollection
    {
        /** @var ?User */
        $user = User::query()
            ->where('username', $username)
            ->with('sftpAccounts')
            ->first();
        if (! $user) {
            abort(new JsonResponse([
                'message' => 'Project not found',
            ], 404));
        }

        return new SftpAccountCollection($user->sftpAccounts);
    }

    #[OA\Post(
        path: '/projects/{username}/sftp-accounts',
        summary: 'Create an SFTP account',
        security: [['bearerAuth' => []]],
        tags: ['SFTP Accounts'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['sftp_username', 'auth_method'],
            properties: [
                new OA\Property(
                    property: 'sftp_username',
                    type: 'string',
                    example: 'johndoe_backup',
                    description: 'Name of the SFTP account: "<project username>_<name>", or just "<name>", which gets the prefix added. At most 32 characters with the prefix. Also accepted as `username`; documented under this name because `username` is already this route\'s path parameter.'
                ),
                new OA\Property(
                    property: 'auth_method',
                    type: 'string',
                    example: 'password',
                    description: 'Comma-separated list of "password" and/or "public_key". Each method listed requires its credential below.'
                ),
                new OA\Property(property: 'password', type: 'string', format: 'password', nullable: true, description: 'Required when auth_method includes "password". Minimum 8 characters.'),
                new OA\Property(property: 'public_key', type: 'string', nullable: true, description: 'Required when auth_method includes "public_key". One line of an OpenSSH .pub file: ssh-ed25519, ecdsa-sha2-nistp256/384/521 (or their security-key forms), or ssh-rsa of at least 2048 bits. DSA keys are refused.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'SFTP account created', content: new OA\JsonContent(ref: '#/components/schemas/SftpAccount')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'The project is being deleted (problems code `project_busy`)', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return SftpAccountResource
     */
    public function store($username, SftpAccountStoreRequest $request, System $system)
    {
        /** @var ?User */
        $user = User::query()->where('username', $username)->first();
        if (! $user) {
            abort(new JsonResponse([
                'message' => 'Project not found',
            ], 404));
        }

        /** @var array{username: string, auth_method: string, password: ?string, public_key: ?string} $params */
        $params = $request->validated();

        return new SftpAccountResource($system->sftp()->createAccount($user, $params));
    }

    #[OA\Put(
        path: '/projects/{username}/sftp-accounts/{sftpUser}',
        summary: 'Update an SFTP account',
        security: [['bearerAuth' => []]],
        tags: ['SFTP Accounts'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sftpUser', in: 'path', required: true, description: 'The SFTP account name, with or without its "<project username>_" prefix.', schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['auth_method'],
            properties: [
                new OA\Property(
                    property: 'auth_method',
                    type: 'string',
                    example: 'password',
                    description: 'Comma-separated list of "password" and/or "public_key". Each method listed requires its credential below; a method left out is turned off.'
                ),
                new OA\Property(property: 'password', type: 'string', format: 'password', nullable: true),
                new OA\Property(property: 'public_key', type: 'string', nullable: true, description: 'One line of an OpenSSH .pub file: ssh-ed25519, ecdsa-sha2-nistp256/384/521 (or their security-key forms), or ssh-rsa of at least 2048 bits. DSA keys are refused.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'SFTP account updated', content: new OA\JsonContent(ref: '#/components/schemas/SftpAccount')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The project is being deleted (problems code `project_busy`)', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return SftpAccountResource
     */
    public function update($username, string $sftpUsername, SftpAccountUpdateRequest $request, System $system)
    {
        $user = $this->projectOr404($username);

        /** @var array{auth_method: string, password: ?string, public_key: ?string} $params */
        $params = $request->validated();

        return new SftpAccountResource($system->sftp()->updateAccount($user, $sftpUsername, $params));
    }

    #[OA\Delete(
        path: '/projects/{username}/sftp-accounts/{sftpUser}',
        summary: 'Delete an SFTP account',
        description: 'The login and its key or password are gone for good and the account stops working at once; the files '
            .'it uploaded stay. This cannot be undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['SFTP Accounts'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sftpUser', in: 'path', required: true, description: 'The SFTP account name, with or without its "<project username>_" prefix.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'SFTP account deleted', content: new OA\JsonContent(ref: '#/components/schemas/SftpAccount')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The project is being deleted (problems code `project_busy`)', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
        ],
    )]
    public function destroy(string $username, string $sftpUsername, System $system): SftpAccountResource
    {
        $user = $this->projectOr404($username);

        return new SftpAccountResource($system->sftp()->deleteAccount($user, $sftpUsername));
    }

    #[OA\Post(
        path: '/projects/{username}/sftp-accounts/{sftpUser}/kill-sessions',
        summary: 'End the open SFTP sessions of one account',
        description: 'Works for any project that has SFTP accounts, classic or container. Only the named account is '
            .'affected: the project\'s other accounts share its Linux uid, so killing by uid would end their '
            .'sessions too. A project or account that does not exist is a 404; an account with no open session '
            .'answers 0, so the call is safe to repeat.',
        security: [['bearerAuth' => []]],
        tags: ['SFTP Accounts'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sftpUser', in: 'path', required: true, description: 'The SFTP account name, with or without its "<project username>_" prefix.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sessions ended', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'killed', type: 'integer', example: 2, description: 'How many sessions were open when the call arrived.'),
                ])],
            )),
            new OA\Response(response: 404, description: 'Project or account not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function killSessions(string $username, string $sftpUsername, System $system): JsonResponse
    {
        $user = $this->projectOr404($username);

        $sftpAccount = $system->sftp()->accountOr404($user, $sftpUsername);

        return new JsonResponse([
            'data' => ['killed' => $system->sftp()->killSessions([$sftpAccount->username])],
        ]);
    }

    #[OA\Post(
        path: '/projects/{username}/sftp-accounts/kill-sessions',
        summary: 'End every open SFTP session of a project',
        description: 'Works for any project that has SFTP accounts, classic or container. Ends the sessions of '
            .'every account of the project and answers how many were open; a project with no SFTP account or no '
            .'open session answers 0.',
        security: [['bearerAuth' => []]],
        tags: ['SFTP Accounts'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Sessions ended', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'killed', type: 'integer', example: 3, description: 'How many sessions were open when the call arrived.'),
                ])],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function killSessionsAll(string $username, System $system): JsonResponse
    {
        $user = $this->projectOr404($username);

        $logins = array_map(
            static fn (SftpAccount $account): string => $account->username,
            $user->getSftpAccounts(),
        );

        return new JsonResponse([
            'data' => ['killed' => $system->sftp()->killSessions($logins)],
        ]);
    }
}
