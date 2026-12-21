<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\FtpAccountStoreRequest;
use App\Http\Requests\FtpAccountUpdateRequest;
use App\Http\Resources\FtpAccountCollection;
use App\Http\Resources\FtpAccountResource;
use App\Lib\Limits\CreateLock;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\ProjectDeleter;
use App\Models\FtpAccount;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class FtpAccountController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/ftp-accounts',
        summary: 'List FTP accounts for a user',
        security: [['bearerAuth' => []]],
        tags: ['FTP Accounts'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of FTP accounts', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FtpAccount'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function index(string $username): FtpAccountCollection
    {
        /** @var ?User */
        $user = User::query()
            ->where('username', $username)
            ->with('ftpAccounts.userModel')
            ->first();
        if (! $user) {
            abort(new JsonResponse([
                'message' => 'Project not found',
            ], 404));
        }

        return new FtpAccountCollection($user->ftpAccounts);
    }

    #[OA\Post(
        path: '/projects/{username}/ftp-accounts',
        summary: 'Create an FTP account',
        security: [['bearerAuth' => []]],
        tags: ['FTP Accounts'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['user', 'domain', 'password'],
            properties: [
                new OA\Property(property: 'user', type: 'string', example: 'ftpuser1'),
                new OA\Property(property: 'domain', type: 'string', example: 'example.com'),
                new OA\Property(property: 'password', type: 'string', format: 'password'),
                new OA\Property(property: 'directory', type: 'string', nullable: true, example: '/example.com/public_html', description: 'An existing directory inside the project home the account is limited to: /project on a repository-deployed project, a domain\'s /<domain>/public_html (its document_root) on traditional PHP hosting, which has no /public_html at the top of the home. Omitted, the account gets the whole home; on traditional PHP hosting its top belongs to root, so files go into the domain folders below it.'),
                new OA\Property(property: 'unlimited_quota', type: 'boolean', example: true, description: 'Send true, or omit quota, for an account with no quota of its own. It reads back as `details.unlimited_quota: true`; `details.quota` then holds the project\'s disk space limit (-1 when its disk space is unlimited), not 0.'),
                new OA\Property(property: 'quota', type: 'integer', nullable: true, example: 1024, description: 'Quota in MB, capped at the project\'s disk space limit. Omit it, or send 0, for an account with no quota of its own.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'FTP account created', content: new OA\JsonContent(ref: '#/components/schemas/FtpAccount')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return FtpAccountResource
     */
    public function store($username, FtpAccountStoreRequest $request)
    {
        /** @var ?User */
        $user = User::query()->withCount('ftpAccounts')->where('username', $username)->first();
        if (! $user) {
            abort(new JsonResponse([
                'message' => 'Project not found',
            ], 404));
        }

        $this->refuseOverLimit($user, $user->ftp_accounts_count);

        /**
         * @var array{
         *   user: string,
         *   domain: string,
         *   password: string,
         *   directory: ?string,
         *   unlimited_quota: bool,
         *   quota: ?int
         * }
         */
        $params = $request->validated();

        // A domain name has no case, a pure-ftpd login has: the login takes the domain as the project holds it, so
        // `x@SHOP.TEST` is not created as a second spelling that only logs in typed that way.
        $domain = $user->domains()->getQuery()->where('domain', strtolower($params['domain']))->value('domain');
        if (! is_string($domain)) {
            throw ValidationException::withMessages([
                'domain' => 'Invalid value.',
            ]);
        }

        $ftpUser = "{$params['user']}@{$domain}";
        $this->refuseTakenLogin($user, $ftpUser);

        $password = $params['password'];
        $directory = '/';
        if (! empty($params['directory'])) {
            $directory .= trim($params['directory'], '/');
        }
        $quota = $request->getQuota();
        $realQuota = $user->getRealFtpAccountQuota($quota);

        // Counted again under the lock: a create sent alongside this one has added its row by then.
        /** @var FtpAccount */
        $ftpAccount = CreateLock::hold($user, 'ftp_accounts', function () use ($user, $ftpUser, $password, $directory, $quota, $realQuota): FtpAccount {
            ProjectDeleter::assertNotDeleting($user);
            $this->refuseOverLimit($user, $user->ftpAccounts()->count());
            $this->refuseTakenLogin($user, $ftpUser);

            $user->project()->ftp()->create($ftpUser, $password, $directory, $realQuota);

            /** @var FtpAccount */
            return FtpAccount::create([
                'user_id' => $user->id,
                'user' => $ftpUser,
                'directory' => $directory,
                'details' => [
                    'unlimited_quota' => ($quota === null),
                    'quota' => $realQuota,
                ],
            ]);
        });

        return new FtpAccountResource($ftpAccount);
    }

    /**
     * `Deploy@shop.test` beside `deploy@shop.test` is one login to the person typing it: pure-ftpd tells them apart and
     * the default SQLite store compares them case-sensitively, so both were created and each password opened a
     * different account. A login another account of the project spells in another case is refused. Checked again
     * under the create lock, so two creates of one login sent together get this answer too.
     */
    private function refuseTakenLogin(User $user, string $ftpUser): void
    {
        $query = $user->ftpAccounts()->getQuery();
        $column = $query->getQuery()->getGrammar()->wrap('user');
        if ($query->whereRaw("LOWER({$column}) = ?", [mb_strtolower($ftpUser)])->exists()) {
            throw ValidationException::withMessages([
                'user' => 'User already exists.',
            ]);
        }
    }

    private function refuseOverLimit(User $user, int $count): void
    {
        $limit = ResourceLimit::reached($user->getFtpAccountsLimit(), $count);
        if ($limit !== null) {
            abort(new JsonResponse([
                'message' => "FTP accounts limit of {$limit} reached.",
                'error_type' => 'ftp_accounts_limit_reached',
            ], 422));
        }
    }

    #[OA\Put(
        path: '/projects/{username}/ftp-accounts/{ftpUser}',
        summary: 'Update an FTP account',
        security: [['bearerAuth' => []]],
        tags: ['FTP Accounts'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ftpUser', in: 'path', required: true, schema: new OA\Schema(type: 'string', example: 'ftpuser1@example.com')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'password', type: 'string', format: 'password', nullable: true),
                new OA\Property(property: 'unlimited_quota', type: 'boolean', description: 'Send true, or send quota: 0, for an account with no quota of its own. It reads back as `details.unlimited_quota: true`; `details.quota` then holds the project\'s disk space limit (-1 when its disk space is unlimited), not 0.'),
                new OA\Property(property: 'quota', type: 'integer', nullable: true, description: 'Quota in MB, capped at the project\'s disk space limit. 0 means no quota of its own.'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'FTP account updated', content: new OA\JsonContent(ref: '#/components/schemas/FtpAccount')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $ftpUser
     * @return FtpAccountResource
     */
    public function update($username, $ftpUser, FtpAccountUpdateRequest $request)
    {
        $user = $this->projectOr404($username);

        $ftpAccount = $this->ftpAccountOr404($user, $ftpUser);

        /**
         * @var array{
         *   password: ?string,
         *   unlimited_quota: bool,
         *   quota: ?int
         * }
         */
        $params = $request->validated();

        if ($request->quotaProvided()) {
            $quota = $request->getQuota();
        } else {
            // Neither field was sent: keep the account's current quota
            // instead of letting getQuota()'s int cast silently zero it out.
            $existing = $ftpAccount->getDetails();
            $quota = ($existing['unlimited_quota'] ?? false) ? null : ($existing['quota'] ?? null);
        }
        $realQuota = $user->getRealFtpAccountQuota($quota);
        $password = $params['password'] ?? null;

        if (! $user->project()->ftp()->update($ftpAccount->user, $password, $realQuota)) {
            $this->notFound($ftpUser);
        }
        $user->project()->ftp()->keepQuotaCounter($ftpAccount->directory, $realQuota);
        $ftpAccount->setDetails([
            'unlimited_quota' => ($quota === null),
            'quota' => $realQuota,
        ]);
        $ftpAccount->save();

        return new FtpAccountResource($ftpAccount);
    }

    #[OA\Delete(
        path: '/projects/{username}/ftp-accounts/{ftpUser}',
        summary: 'Delete an FTP account',
        description: 'The login stops working at once and the account and its password are gone for good; the files it '
            .'uploaded stay. This cannot be undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['FTP Accounts'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ftpUser', in: 'path', required: true, schema: new OA\Schema(type: 'string', example: 'ftpuser1@example.com')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'FTP account deleted', content: new OA\JsonContent(ref: '#/components/schemas/FtpAccount')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $ftpUser
     * @return FtpAccountResource
     */
    public function destroy($username, $ftpUser)
    {
        $user = $this->projectOr404($username);

        $ftpAccount = $this->ftpAccountOr404($user, $ftpUser);

        $user->project()->ftp()->delete($ftpAccount->user);
        $ftpAccount->delete();
        if (! $user->ftpAccounts()->where('directory', $ftpAccount->directory)->exists()) {
            $user->project()->ftp()->forgetQuotaCounter($ftpAccount->directory);
        }

        return new FtpAccountResource($ftpAccount);
    }

    private function ftpAccountOr404(User $user, string $ftpUser): FtpAccount
    {
        $ftpAccount = $user->findFtpAccount($ftpUser);
        if ($ftpAccount === null) {
            $this->notFound($ftpUser);
        }

        return $ftpAccount;
    }

    /** Also when a delete removed the login while an update was on its way to it. */
    private function notFound(string $ftpUser): never
    {
        abort(new JsonResponse([
            'message' => "FTP account '{$ftpUser}' not found. An account is addressed as <user>@<domain>, "
                .'or by <user> alone while only one of the project\'s accounts has it.',
        ], 404));
    }
}
