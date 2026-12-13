<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\SftpAccountStoreRequest;
use App\Http\Requests\SftpAccountUpdateRequest;
use App\Http\Resources\SftpAccountCollection;
use App\Http\Resources\SftpAccountResource;
use App\Lib\Limits\CreateLock;
use App\Lib\Limits\ResourceLimit;
use App\Models\SftpAccount;
use App\Models\User;
use App\System;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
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
        ],
    )]
    /**
     * @param  string  $username
     * @return SftpAccountResource
     */
    public function store($username, SftpAccountStoreRequest $request, System $system)
    {
        /** @var ?User */
        $user = User::query()->withCount('sftpAccounts')->where('username', $username)->first();
        if (! $user) {
            abort(new JsonResponse([
                'message' => 'Project not found',
            ], 404));
        }

        $this->refuseOverLimit($user, $user->sftp_accounts_count);

        /**
         * @var array{
         *   username: string,
         *   auth_method: string,
         *   password: ?string,
         *   public_key: ?string,
         * }
         */
        $params = $request->validated();
        $params['username'] = $user->qualifySftpAccount($params['username']);

        $this->assertAccountNameFree($params['username']);

        $this->authMethods($params);

        if (! empty($params['password'])) {
            $params['password'] = $this->hashPassword($params['password']);
        }

        // Counted again under the lock: a create sent alongside this one has added its row by then.
        $sftpAccount = CreateLock::hold($user, 'sftp_accounts', function () use ($user, $params): SftpAccount {
            $this->refuseOverLimit($user, $user->sftpAccounts()->count());

            return $this->createAccount([
                'user_id' => $user->id,
                'username' => $params['username'],
                'auth_method' => $params['auth_method'],
                'password' => $params['password'] ?? null,
                'public_key' => $params['public_key'] ?? null,
            ]);
        });

        $system->sftp()->rebuildSftpAccounts();

        return new SftpAccountResource($sftpAccount);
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
        ],
    )]
    /**
     * @param  string  $username
     * @return SftpAccountResource
     */
    public function update($username, string $sftpUsername, SftpAccountUpdateRequest $request, System $system)
    {
        $user = $this->projectOr404($username);

        /**
         * @var array{
         *   auth_method: string,
         *   password: ?string,
         *   public_key: ?string,
         * }
         */
        $params = $request->validated();

        $sftpAccount = $this->accountOr404($user, $sftpUsername);

        [$authPassword, $authKey] = $this->authMethods($params);

        $newParams = ['auth_method' => $params['auth_method']];
        if ($authPassword) {
            $newParams['password'] = $this->hashPassword($params['password']);
        }
        if ($authKey) {
            $newParams['public_key'] = $params['public_key'];
        }

        $sftpAccount->update($newParams);

        $system->sftp()->rebuildSftpAccounts();

        // A session opened with the replaced credential would keep its access until the client disconnects;
        // ended after the rebuild, so a client that reconnects at once meets the new credential.
        $system->sftp()->endSessions([$sftpAccount->username]);

        return new SftpAccountResource($sftpAccount);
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
        ],
    )]
    public function destroy(string $username, string $sftpUsername, System $system): SftpAccountResource
    {
        $user = $this->projectOr404($username);

        $sftpAccount = $this->accountOr404($user, $sftpUsername);

        $system->sftp()->endSessions([$sftpAccount->username]);

        $user->sftpAccounts()->where('username', $sftpAccount->username)->delete();

        $system->sftp()->rebuildSftpAccounts();

        return new SftpAccountResource($sftpAccount);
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

        $sftpAccount = $this->accountOr404($user, $sftpUsername);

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

    private function accountOr404(User $user, string $sftpUsername): SftpAccount
    {
        /** @var ?SftpAccount */
        $sftpAccount = SftpAccount::query()
            ->where('user_id', $user->id)
            ->where('username', $user->qualifySftpAccount($sftpUsername))
            ->first();

        if (! $sftpAccount) {
            abort(new JsonResponse([
                'message' => 'Account not found',
            ], 404));
        }

        return $sftpAccount;
    }

    private function refuseOverLimit(User $user, int $count): void
    {
        $limit = ResourceLimit::reached($user->getSftpAccountsLimit(), $count);
        if ($limit !== null) {
            abort(new JsonResponse([
                'message' => "SFTP accounts limit of {$limit} reached.",
                'error_type' => 'sftp_accounts_limit_reached',
            ], 422));
        }
    }

    /**
     * An account name is unique on the host.
     *
     * @throws ValidationException
     */
    private function assertAccountNameFree(string $name): void
    {
        if (SftpAccount::query()->where('username', $name)->exists()) {
            throw $this->nameTaken();
        }
    }

    /**
     * A concurrent create of the same name passes {@see assertAccountNameFree()} too; the unique index refuses it.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws ValidationException
     */
    private function createAccount(array $row): SftpAccount
    {
        try {
            return SftpAccount::create($row);
        } catch (UniqueConstraintViolationException) {
            throw $this->nameTaken();
        }
    }

    private function nameTaken(): ValidationException
    {
        return ValidationException::withMessages([
            'username' => 'Username not available',
        ]);
    }

    /**
     * Which of password and public-key auth the comma-separated `auth_method` asks for, each with its secret present.
     *
     * @param  array{auth_method: string, password: ?string, public_key: ?string}  $params
     * @return array{0: bool, 1: bool} password auth, key auth
     *
     * @throws ValidationException
     */
    private function authMethods(array $params): array
    {
        $authPassword = false;
        $authKey = false;
        foreach (explode(',', $params['auth_method']) as $authMethod) {
            if (! in_array($authMethod, ['password', 'public_key'])) {
                throw ValidationException::withMessages([
                    'auth_method' => 'Invalid auth_method',
                ]);
            }
            $authPassword = $authPassword || $authMethod == 'password';
            $authKey = $authKey || $authMethod == 'public_key';
        }

        if ($authPassword && empty($params['password'])) {
            throw ValidationException::withMessages([
                'password' => 'Password is required',
            ]);
        }

        if ($authKey && empty($params['public_key'])) {
            throw ValidationException::withMessages([
                'public_key' => 'Public key is required',
            ]);
        }

        return [$authPassword, $authKey];
    }

    /** SHA-512 crypt (`$6$`, 5000 rounds) with a random salt. */
    private function hashPassword(string $password): string
    {
        $salt = '$6$rounds=5000$'.bin2hex(random_bytes(16)).'$';

        return crypt($password, $salt);
    }
}
