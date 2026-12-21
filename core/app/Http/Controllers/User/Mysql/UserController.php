<?php

namespace App\Http\Controllers\User\Mysql;

use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MysqlUserChangePasswordRequest;
use App\Http\Requests\MysqlUserRenameRequest;
use App\Http\Requests\MysqlUserStoreRequest;
use App\Http\Resources\MysqlUserCollection;
use App\Http\Resources\MysqlUserResource;
use App\Lib\Limits\CreateLock;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Project\ProjectIdle;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql\Logins;
use App\System\Services\Mysql\SsoAccount;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Throwable;

class UserController extends Controller
{
    /** MySQL's limit on a user name's length. */
    private const MAX_NAME_LENGTH = 32;

    #[OA\Get(
        path: '/projects/{username}/mysql/users',
        summary: 'List MySQL users of a project',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Users'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of MySQL users', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/MysqlUser'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'sites-db refused reading a user\'s privileges (code mysql_user_refused)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     */
    public function index($username): MysqlUserCollection
    {
        $user = $this->projectOr404($username);

        $mysql = app(System::class)->mysql();
        $mysqlUsers = [];
        foreach ($user->mysqlUsers as $mysqlUser) {
            $privs = $mysql->privileges()->showPrivileges($mysqlUser->user);
            $mysqlUser->databases = array_keys($privs);
            $mysqlUsers[] = $mysqlUser;
        }

        return new MysqlUserCollection($mysqlUsers);
    }

    #[OA\Get(
        path: '/projects/{username}/mysql/users/{dbuser}',
        summary: 'Get a MySQL user',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'MySQL user details', content: new OA\JsonContent(ref: '#/components/schemas/MysqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbuser
     * @return MysqlUserResource
     */
    public function show($username, $dbuser)
    {
        $user = $this->projectOr404($username);

        $dbuser = $this->mysqlUserOr404($user, $dbuser);

        return new MysqlUserResource($dbuser);
    }

    #[OA\Post(
        path: '/projects/{username}/mysql/users',
        summary: 'Create a MySQL user',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Users'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'password'],
            properties: [
                new OA\Property(property: 'name', type: 'string', example: 'dbuser1'),
                new OA\Property(property: 'password', type: 'string', format: 'password', example: 'SecureP@ss1'),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'MySQL user created', content: new OA\JsonContent(ref: '#/components/schemas/MysqlUser')),
            new OA\Response(response: 422, description: 'Validation error, or sites-db refused the statement (code mysql_user_refused)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return MysqlUserResource
     */
    public function store($username, MysqlUserStoreRequest $request)
    {
        $user = $this->projectOr404($username);

        /** @var array{name: string, password: string} */
        $params = $request->validated();
        $dbuser = $params['name'];

        if (! Str::startsWith($dbuser, $user->getMysqlPrefix())) {
            $dbuser = $user->getMysqlPrefix().$dbuser;
        }

        $this->refuseUnusableName($user, $dbuser);

        // Checked again under the lock: two creates of one name sent together both passed the check above, and the
        // second CREATE USER failed with the server's raw error 1396 instead of this check's answer.
        /** @var MysqlUser */
        $created = CreateLock::hold($user, 'mysql_users', function () use ($user, $dbuser, $params): MysqlUser {
            ProjectDeleter::assertNotDeleting($user);
            $this->refuseUnusableName($user, $dbuser);

            $mysql = app(System::class)->mysql();
            $mysql->users()->createUser($dbuser, $params['password']);

            /** @var MysqlUser $created */
            $created = MysqlUser::create([
                'user_id' => $user->id,
                'user' => $dbuser,
            ]);
            (new Logins($user, $mysql))->lockIfSuspended($dbuser);

            return $created;
        });

        return new MysqlUserResource($created);
    }

    #[OA\Delete(
        path: '/projects/{username}/mysql/users/{dbuser}',
        summary: 'Delete a MySQL user',
        x: ['mcp-description' => 'Deletes the MySQL user and its grants; its password stops working at once and an '
            .'application still using it starts failing. The databases and their data stay. This cannot be '
            .'undone: ask the operator to confirm first.'],
        security: [['bearerAuth' => []]],
        tags: ['MySQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'MySQL user deleted, also when the database server no longer had the account', content: new OA\JsonContent(ref: '#/components/schemas/MysqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'The user the site connects as: the deploy\'s application user, or the one the project\'s WordPress names in wp-config.php (code managed_database); or sites-db refused the statement (code mysql_user_refused)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbuser
     * @return MysqlUserResource
     */
    public function destroy($username, $dbuser)
    {
        $user = $this->projectOr404($username);

        $dbuser = $this->mysqlUserOr404($user, $dbuser);
        $this->refuseSiteDatabaseUser($user, $dbuser);

        $mysql = app(System::class)->mysql();
        $mysql->users()->deleteUser($dbuser->user);
        $dbuser->delete();

        return new MysqlUserResource($dbuser);
    }

    #[OA\Put(
        path: '/projects/{username}/mysql/users/{dbuser}/rename',
        summary: 'Rename a MySQL user',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name'],
            properties: [new OA\Property(property: 'name', type: 'string', example: 'newname')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'MySQL user renamed', content: new OA\JsonContent(ref: '#/components/schemas/MysqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Another rename of the project\'s users, or a rename of one of its databases, is queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error, the deploy\'s application user (code managed_database), the database server no longer has the account (code mysql_user_missing), or sites-db refused the statement (code mysql_user_refused)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * One rename of the project's users at a time, none while a database rename moves their grants by the names it
     * read when it started, and the user looked up again under the lock.
     *
     * @param  string  $username
     * @param  string  $dbuser
     * @return MysqlUserResource
     */
    public function rename($username, $dbuser, MysqlUserRenameRequest $request)
    {
        $user = $this->projectOr404($username);

        $dbuser = $this->mysqlUserOr404($user, $dbuser);

        /**
         * @var array{
         *   name: string
         * } $params
         */
        $params = $request->validated();

        $newName = $user->qualifyMysqlUser($params['name']);

        $this->refuseUnusableName($user, $newName, $dbuser->user);

        // Saving a user under the name it already has (a form sent back unchanged) is nothing to do: MySQL refuses
        // RENAME USER onto the same name with error 1396.
        if ($newName === $dbuser->user) {
            return new MysqlUserResource($dbuser);
        }

        // wp-config.php names this user, so renaming it would take the site down.
        if (app(SiteDatabase::class)->userOf($user) === $dbuser->user) {
            throw ValidationException::withMessages([
                'name' => "The MySQL user '{$dbuser->user}' is the one the project's WordPress connects as (DB_USER in wp-config.php) "
                    .'and cannot be renamed while the site uses it.',
            ]);
        }

        $this->refuseAppDatabaseUser($user, $dbuser, 'renamed');

        ProjectIdle::holding($user, function () use ($user, $dbuser, $newName): void {
            ProjectIdle::assertNoMysqlRename($user);
            if (! $user->mysqlUsers()->getQuery()->whereKey($dbuser->getKey())->where('user', $dbuser->user)->exists()) {
                abort(404, 'Not found');
            }
            $this->refuseUnusableName($user, $newName, $dbuser->user);

            $mysql = app(System::class)->mysql();
            $mysql->users()->renameUser($dbuser->user, $newName);
            $dbuser->update([
                'user' => $newName,
            ]);
            (new Logins($user, $mysql))->lockIfSuspended($newName);
        });

        return new MysqlUserResource($dbuser);
    }

    #[OA\Put(
        path: '/projects/{username}/mysql/users/{dbuser}/change-password',
        summary: 'Change a MySQL user password',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Users'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['password'],
            properties: [new OA\Property(property: 'password', type: 'string', format: 'password', example: 'NewSecureP@ss1')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Password changed; when the project\'s WordPress connects as this user (DB_USER in wp-config.php), DB_PASSWORD there is changed with it', content: new OA\JsonContent(ref: '#/components/schemas/MysqlUser')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error, the database server no longer has the account (code mysql_user_missing), sites-db refused the statement (code mysql_user_refused), the deploy\'s application user (code managed_database), or the site\'s wp-config.php could not be given the new password (code site_config_unwritable)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbuser
     * @return MysqlUserResource
     */
    public function changePassword($username, $dbuser, MysqlUserChangePasswordRequest $request)
    {
        $user = $this->projectOr404($username);

        $dbuser = $this->mysqlUserOr404($user, $dbuser);

        /**
         * @var array{
         *   password: string
         * } $params
         */
        $params = $request->validated();
        $this->refuseAppDatabaseUser($user, $dbuser, 'given a new password here');

        $mysql = app(System::class)->mysql();
        $this->keepSitePassword($user, $dbuser, $params['password'], fn () => $mysql->users()->changeUserPassword($dbuser->user, $params['password']));
        (new Logins($user, $mysql))->lockIfSuspended($dbuser->user);
        $this->endSessions($dbuser->user);
        $dbuser->touch();
        $this->keepAppDatabasePassword($user, $dbuser, $params['password']);

        return new MysqlUserResource($dbuser);
    }

    /**
     * 422 for the user the site connects as, as DatabaseController refuses the database it runs on: deleting the user
     * WordPress names in wp-config.php (DB_USER) would take the site down. The deploy's application user is the one the
     * running app connects as until the next deploy.
     */
    private function refuseSiteDatabaseUser(User $user, MysqlUser $dbuser): void
    {
        $this->refuseAppDatabaseUser($user, $dbuser, 'deleted');

        if (app(SiteDatabase::class)->userOf($user) === $dbuser->user) {
            throw ProblemException::one(
                'user',
                'managed_database',
                "The MySQL user '{$dbuser->user}' is the one the project's WordPress connects as (DB_USER in wp-config.php) "
                .'and cannot be deleted while the site uses it.'
            );
        }
    }

    /**
     * 422 for the deploy's application user: the running app connects as it with the password in its compose
     * environment until the next deploy, which made the user again when it had been renamed.
     */
    private function refuseAppDatabaseUser(User $user, MysqlUser $dbuser, string $change): void
    {
        if (AppDatabase::isManagedUser($user, $dbuser->user)) {
            throw ProblemException::one(
                'user',
                'managed_database',
                "The MySQL user '{$dbuser->user}' is the application's, managed by the deploy, and cannot be {$change}."
            );
        }
    }

    /**
     * ALTER USER refuses the old password to new sign-ins only, so the connections opened with it are ended here, as
     * SFTP and FTP end theirs on a change. Ending them cannot undo the change, so a failure to is logged rather than
     * answered.
     */
    private function endSessions(string $name): void
    {
        try {
            app(System::class)->mysql()->users()->killSessions($name);
        } catch (Throwable $e) {
            Log::warning('The open sessions of a MySQL user whose password changed could not be ended', ['user' => $name, 'error' => $e->getMessage()]);
        }
    }

    private function mysqlUserOr404(User $user, string $dbuser): MysqlUser
    {
        /** @var ?MysqlUser $mysqlUser */
        $mysqlUser = $user->mysqlUsers()->getQuery()->where('user', $user->qualifyMysqlUser($dbuser))->first();
        if (! $mysqlUser) {
            abort(404, 'Not found');
        }

        return $mysqlUser;
    }

    /**
     * WordPress signs in with DB_PASSWORD of wp-config.php, so the site's user gets the new password there first, and
     * the old one back when the server refuses the change: the account and the site never disagree.
     *
     * @param  callable(): void  $change
     */
    private function keepSitePassword(User $user, MysqlUser $dbuser, string $password, callable $change): void
    {
        $site = app(SiteDatabase::class);
        if ($site->userOf($user) !== $dbuser->user) {
            $change();

            return;
        }

        $old = $site->passwordOf($user);
        try {
            $site->usePassword($user, $password);
        } catch (Throwable $e) {
            throw ProblemException::one(
                'password',
                'site_config_unwritable',
                "The MySQL user '{$dbuser->user}' is the one the project's WordPress connects as, and its wp-config.php "
                ."could not be given the new password, so the password is unchanged: {$e->getMessage()}",
            );
        }

        try {
            $change();
        } catch (Throwable $e) {
            if ($old !== null) {
                $site->usePassword($user, $old);
            }

            throw $e;
        }
    }

    /** AppDatabase::provision() re-sets the app user's stored password on every deploy, so the stored copy changes with it. */
    private function keepAppDatabasePassword(User $user, MysqlUser $dbuser, string $password): void
    {
        if ($dbuser->user === AppDatabase::nameFor($user)) {
            $user->setDetails([AppDatabase::PASSWORD_DETAIL => $password]);
            $user->save();
        }
    }

    /**
     * 422 for a prefixed name MySQL reserves, cannot hold, or another of the
     * project's users has (RENAME USER would fail as a 500). `$current` is the
     * user being renamed, which may keep its name.
     */
    private function refuseUnusableName(User $user, string $name, ?string $current = null): void
    {
        if (in_array(strtolower($name), ['root', 'mysql', 'admin', 'administrator', 'sys'])) {
            throw ValidationException::withMessages([
                'name' => 'This username is reserved by MySQL and cannot be used.',
            ]);
        }

        if (SsoAccount::isReservedName($name)) {
            throw ValidationException::withMessages([
                'name' => 'MySQL user names starting with sso_ are reserved for the phpMyAdmin accounts of projects.',
            ]);
        }

        if (strlen($name) > self::MAX_NAME_LENGTH) {
            throw ValidationException::withMessages([
                'name' => 'MySQL user name with prefix exceeds '.self::MAX_NAME_LENGTH.' characters (MySQL limit). Current length: '.strlen($name).' characters.',
            ]);
        }

        if ($name !== $current && $user->mysqlUsers()->getQuery()->where('user', $name)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'User with given name already exists.',
            ]);
        }
    }
}
