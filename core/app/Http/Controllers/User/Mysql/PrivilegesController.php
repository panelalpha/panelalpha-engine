<?php

namespace App\Http\Controllers\User\Mysql;

use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MysqlPrivilegesUpdateRequest;
use App\Lib\Project\ProjectIdle;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use OpenApi\Attributes as OA;

class PrivilegesController extends Controller
{
    /** How long one save may hold its grant's lock, and how long another waits for it. */
    private const GRANT_LOCK_SECONDS = 60;

    private const GRANT_LOCK_WAIT_SECONDS = 30;

    #[OA\Get(
        path: '/projects/{username}/mysql/privileges/{dbuser}/{dbname}',
        summary: 'Get MySQL privileges for a user on a database',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Privileges'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Privileges data', content: new OA\JsonContent(ref: '#/components/schemas/MysqlPrivileges')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'sites-db refused the statement (code mysql_user_refused)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbuser
     * @param  string  $dbname
     * @return JsonResponse
     */
    public function show($username, $dbuser, $dbname)
    {
        $user = $this->projectOr404($username);

        /** @var ?MysqlUser */
        $dbuser = $user->mysqlUsers()->getQuery()->where('user', $user->qualifyMysqlUser($dbuser))->first();
        if (! $dbuser) {
            abort(404, 'Not found');
        }

        /** @var ?MysqlDatabase */
        $db = $user->mysqlDatabases()->getQuery()->where('database', $user->qualifyMysqlDatabase($dbname))->first();
        if (! $db) {
            abort(404, 'Not found');
        }

        $mysql = app(System::class)->mysql();
        $privs = $mysql->privileges()->showPrivileges($dbuser->user);
        $data = $privs[$db->database] ?? '';

        return new JsonResponse(['data' => $data]);
    }

    #[OA\Put(
        path: '/projects/{username}/mysql/privileges/{dbuser}/{dbname}',
        summary: 'Update MySQL privileges for a user on a database',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Privileges'],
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
            new OA\Response(response: 422, description: 'Validation error, the grant the site or the deploy\'s application runs on (code managed_database), the database server no longer has the account (code mysql_user_missing), or sites-db refused the statement (code mysql_user_refused)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of this grant is still running, the project is queueing a job, or a rename of one of its databases is queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbuser
     * @param  string  $dbname
     * @return JsonResponse
     */
    public function update($username, $dbuser, $dbname, MysqlPrivilegesUpdateRequest $request)
    {
        $user = $this->projectOr404($username);

        /** @var ?MysqlUser */
        $dbuser = $user->mysqlUsers()->getQuery()->where('user', $user->qualifyMysqlUser($dbuser))->first();
        if (! $dbuser) {
            abort(404, 'Not found');
        }

        /** @var ?MysqlDatabase */
        $db = $user->mysqlDatabases()->getQuery()->where('database', $user->qualifyMysqlDatabase($dbname))->first();
        if (! $db) {
            abort(404, 'Not found');
        }

        /**
         * @var array{
         *   privileges: string
         * } $params
         */
        $params = $request->validated();

        if ($params['privileges'] !== 'ALL PRIVILEGES') {
            $this->refuseSiteGrant($user, $dbuser, $db, 'narrowed');
        }

        $mysql = app(System::class)->mysql();
        // A save is a REVOKE and then a GRANT, so concurrent saves could leave the union of two grants.
        // One save of a user's grant on a database at a time; one still waiting after the wait is a 409.
        $this->changingGrant($user, $dbuser, $db, fn () => $mysql->privileges()->updatePrivileges($dbuser->user, $db->database, $params['privileges']));
        $dbuser->touch();

        return new JsonResponse(['success' => true]);
    }

    /**
     * $change of a grant, made holding the project's job lock as a database delete is, and refused while a rename of
     * one of its databases is queued or running: a save racing a delete or rename was kept on the dropped name, where a
     * database created again later inherited it. The user and the database are looked up again under the lock, as a
     * delete or rename may have taken either away since.
     */
    private function changingGrant(User $user, MysqlUser $dbuser, MysqlDatabase $db, callable $change): void
    {
        ProjectIdle::holding($user, function () use ($user, $dbuser, $db, $change): void {
            ProjectIdle::assertNoMysqlRename($user);
            if (! $user->mysqlUsers()->getQuery()->whereKey($dbuser->getKey())->where('user', $dbuser->user)->exists()
                || ! $user->mysqlDatabases()->getQuery()->whereKey($db->getKey())->where('database', $db->database)->exists()) {
                abort(404, 'Not found');
            }

            $this->holdingGrant($dbuser, $db, $change);
        });
    }

    /** Runs $change holding the lock of one user's grant on one database; 409 when another change keeps it past the wait. */
    private function holdingGrant(MysqlUser $dbuser, MysqlDatabase $db, callable $change): void
    {
        $wait = (int) config('mysql.grant_lock_wait_seconds', self::GRANT_LOCK_WAIT_SECONDS);
        try {
            Cache::lock(self::grantLockKey($dbuser->user, $db->database), self::GRANT_LOCK_SECONDS)->block($wait, $change);
        } catch (LockTimeoutException) {
            abort(409, "Another change of the privileges of '{$dbuser->user}' on '{$db->database}' is still running; try again when it has finished.");
        }
    }

    public static function grantLockKey(string $user, string $database): string
    {
        return 'mysql-grant:'.$user.':'.$database;
    }

    #[OA\Delete(
        path: '/projects/{username}/mysql/privileges/{dbuser}/{dbname}',
        summary: 'Revoke all MySQL privileges for a user on a database',
        description: 'The grants go and the user\'s queries on that database start failing until they are granted again; '
            .'the grants are not kept. This cannot be undone. Ask the operator to confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Privileges'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbuser', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Privileges revoked', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'sites-db refused the statement (code mysql_user_refused), or the grant is the one the project\'s WordPress runs on (code managed_database)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'Another change of this grant is still running, the project is queueing a job, or a rename of one of its databases is queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbuser
     * @param  string  $dbname
     * @return JsonResponse
     */
    public function destroy($username, $dbuser, $dbname)
    {
        $user = $this->projectOr404($username);

        /** @var ?MysqlUser */
        $dbuser = $user->mysqlUsers()->getQuery()->where('user', $user->qualifyMysqlUser($dbuser))->first();
        if (! $dbuser) {
            abort(404, 'Not found');
        }

        /** @var ?MysqlDatabase */
        $db = $user->mysqlDatabases()->getQuery()->where('database', $user->qualifyMysqlDatabase($dbname))->first();
        if (! $db) {
            abort(404, 'Not found');
        }

        $this->refuseSiteGrant($user, $dbuser, $db, 'revoked');

        $mysql = app(System::class)->mysql();
        // A revoke between a save's REVOKE and its GRANT would be undone by that GRANT.
        $this->changingGrant($user, $dbuser, $db, fn () => $mysql->privileges()->revokeAllOnDatabase($dbuser->user, $db->database));
        $dbuser->touch();

        return new JsonResponse(['success' => true]);
    }

    /**
     * 422 for the grant the site runs on: the user wp-config.php connects as, on the database it names. Revoking it
     * takes the site down (deleting that user or that database is refused too), and narrowing it to read-only stops
     * WordPress saving posts, comments and options while its pages still serve. The deploy's application user on its
     * database is refused alike: the running app connects with it until the next deploy.
     */
    private function refuseSiteGrant(User $user, MysqlUser $dbuser, MysqlDatabase $db, string $change): void
    {
        if (AppDatabase::isManagedUser($user, $dbuser->user) && $db->database === AppDatabase::nameFor($user)) {
            throw ProblemException::one(
                'privileges',
                'managed_database',
                "The privileges of '{$dbuser->user}' on '{$db->database}' are the application's, managed by the "
                ."deploy, and cannot be {$change}."
            );
        }

        $site = app(SiteDatabase::class);
        if ($site->nameOf($user) !== $db->database || $site->userOf($user) !== $dbuser->user) {
            return;
        }

        throw ProblemException::one(
            'privileges',
            'managed_database',
            "The privileges of '{$dbuser->user}' on '{$db->database}' are the ones the project's WordPress runs on "
            ."(DB_USER and DB_NAME in wp-config.php) and cannot be {$change} while the site uses them."
        );
    }
}
