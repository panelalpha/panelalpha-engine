<?php

namespace App\Http\Controllers\User\Mysql;

use App\Exceptions\MysqlDatabaseInUseException;
use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\MysqlDatabaseExportRequest;
use App\Http\Requests\MysqlDatabaseImportRequest;
use App\Http\Requests\MysqlDatabaseRenameRequest;
use App\Http\Requests\MysqlDatabaseStoreRequest;
use App\Http\Resources\MysqlDatabaseCollection;
use App\Http\Resources\MysqlDatabaseResource;
use App\Http\Resources\TaskResource;
use App\Jobs\RenameMysqlDatabase;
use App\Lib\Limits\CreateLock;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\ProjectIdle;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Projects;
use App\System\Services\Mysql\DatabaseExporter;
use App\System\Services\Mysql\DatabaseImporter;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\SsoAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

class DatabaseController extends Controller
{
    /** MySQL's limit on a database name's length, prefix included. */
    private const MAX_NAME_LENGTH = 64;

    /** @var list<string> */
    private const RESERVED_NAMES = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    /** MySQL's ER_DB_CREATE_EXISTS. */
    private const DATABASE_EXISTS = 1007;

    #[OA\Get(
        path: '/projects/{username}/mysql/databases',
        summary: 'List MySQL databases of a project',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'List of databases', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/MysqlDatabase'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function index(string $username): MysqlDatabaseCollection
    {
        $user = $this->projectOr404($username);

        $mysql = app(System::class)->mysql();

        $databases = [];
        foreach ($user->getMysqlDatabases() as $db) {
            $db->size_bytes = $mysql->databases()->getDatabaseSize($db->database);
            $databases[] = $db;
        }

        return new MysqlDatabaseCollection($databases);
    }

    #[OA\Get(
        path: '/projects/{username}/mysql/databases/{dbname}',
        summary: 'Get a MySQL database',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Database details', content: new OA\JsonContent(ref: '#/components/schemas/MysqlDatabase')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbname
     * @return MysqlDatabaseResource
     */
    public function show($username, $dbname)
    {
        $user = $this->projectOr404($username);

        /** @var ?MysqlDatabase */
        $db = $user->mysqlDatabases()->getQuery()->where('database', $user->qualifyMysqlDatabase($dbname))->first();
        if (! $db) {
            abort(new JsonResponse([
                'message' => 'MySQL database not found',
            ], 404));
        }

        return new MysqlDatabaseResource($db);
    }

    #[OA\Post(
        path: '/projects/{username}/mysql/databases',
        summary: 'Create a MySQL database',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name'],
            properties: [new OA\Property(property: 'name', type: 'string', example: 'wp')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Database created', content: new OA\JsonContent(ref: '#/components/schemas/MysqlDatabase')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return MysqlDatabaseResource
     */
    public function store($username, MysqlDatabaseStoreRequest $request)
    {
        /** @var ?User */
        $user = User::query()->withCount('mysqlDatabases')->where('username', $username)->first();
        if (! $user) {
            abort(new JsonResponse([
                'message' => 'Project not found',
            ], 404));
        }

        /**
         * @var array{
         *   name: string
         * }
         */
        $params = $request->validated();
        $dbname = $params['name'];

        if (! Str::startsWith($dbname, $user->getMysqlPrefix())) {
            $dbname = $user->getMysqlPrefix().$dbname;
        }

        // Check for reserved MySQL database names
        if (in_array(strtolower($dbname), self::RESERVED_NAMES)) {
            throw ValidationException::withMessages([
                'name' => 'This database name is reserved by MySQL and cannot be used.',
            ]);
        }

        // Validate final database name length (MySQL limit is 64 characters)
        if (strlen($dbname) > self::MAX_NAME_LENGTH) {
            throw ValidationException::withMessages([
                'name' => 'Database name with prefix exceeds 64 characters (MySQL limit). Current length: '.strlen($dbname).' characters.',
            ]);
        }

        $recorded = $user->mysqlDatabases()->getQuery()->where('database', $dbname)->exists();
        if (! $recorded) {
            $this->refuseOverLimit($user, $user->mysql_databases_count);
        }

        // Counted again under the lock: a create sent alongside this one has added its row by then.
        /** @var MysqlDatabase */
        $db = CreateLock::hold($user, 'mysql_databases', function () use ($user, $dbname): MysqlDatabase {
            /** @var ?MysqlDatabase $row */
            $row = $user->mysqlDatabases()->where('database', $dbname)->first();
            if ($row !== null) {
                return $this->recreateLost($user, $row);
            }

            $this->refuseOverLimit($user, $user->mysqlDatabases()->count());
            $this->createDatabase($dbname);

            /** @var MysqlDatabase */
            return MysqlDatabase::create([
                'user_id' => $user->id,
                'database' => $dbname,
            ]);
        });

        return new MysqlDatabaseResource($db);
    }

    /**
     * A database the project records but the server no longer has (dropped outside the engine) is created again under
     * its row, empty, so a backup can be restored into it; one the server still has is refused as taken by MySQL itself.
     *
     * @throws ValidationException
     */
    private function recreateLost(User $user, MysqlDatabase $row): MysqlDatabase
    {
        $name = (string) $row->database;
        $this->createDatabase($name);
        Log::warning('Recreated a database the project records but the server no longer had', [
            'username' => $user->username,
            'database' => $name,
        ]);

        return $row;
    }

    private function refuseOverLimit(User $user, int $count): void
    {
        $limit = ResourceLimit::reached($user->getMysqlDatabasesLimit(), $count);
        if ($limit !== null) {
            abort(new JsonResponse([
                'message' => "MySQL databases limit of {$limit} reached.",
                'error_type' => 'mysql_databases_limit_reached',
            ], 422));
        }
    }

    /**
     * A concurrent create of the same name passes the record check too; MySQL refuses the second.
     *
     * @throws ValidationException
     */
    private function createDatabase(string $dbname): void
    {
        try {
            app(System::class)->mysql()->databases()->createDatabase($dbname);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === self::DATABASE_EXISTS) {
                throw ValidationException::withMessages(['name' => 'Database with given name already exists.']);
            }
            throw $e;
        }
    }

    #[OA\Delete(
        path: '/projects/{username}/mysql/databases/{dbname}',
        summary: 'Delete a MySQL database',
        description: 'Deletes the database and every table and row in it; this cannot be undone. Refuses (422 '
            .'`managed_database`) the deploy-managed dind application database (<prefix>app) and the database the '
            .'project\'s WordPress runs on (DB_NAME of its wp-config.php): deleting either takes the site down.',
        x: ['mcp-description' => 'Deletes the database and every table and row in it; this cannot be undone. The '
            .'project\'s MySQL users stay but lose access to it. The database the project\'s site runs on is refused. '
            .'Ask the operator to confirm first.'],
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Database deleted', content: new OA\JsonContent(ref: '#/components/schemas/MysqlDatabase')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Project busy with another job (a restore, backup or rename), or a push of its staging pair is in progress; or another connection keeps one of the database\'s tables locked (code `mysql_database_in_use`), and nothing was deleted', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'The database the project\'s site runs on', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @param  string  $dbname
     * @return MysqlDatabaseResource
     */
    public function destroy($username, $dbname)
    {
        $user = $this->projectOr404($username);

        /**
         * @var ?MysqlDatabase $db
         */
        $db = $user->mysqlDatabases()->getQuery()->where('database', $user->qualifyMysqlDatabase($dbname))->first();
        if (! $db) {
            abort(new JsonResponse([
                'message' => 'MySQL database not found',
            ], 404));
        }

        $this->refuseSiteDatabase($user, $db);
        // A restore, backup or rename of the project reads or writes its databases; dropping one under it answered
        // 200 and the job then failed on "Unknown database" after it had been reported started.
        $this->assertIdle($user);

        $mysql = app(System::class)->mysql();
        // A drop left waiting on a lock outlived the caller's timeout, which then reported a failure, and ran once the
        // lock was released.
        try {
            $mysql->databases()->waitingForLocksAtMost(Databases::CLIENT_LOCK_WAIT_SECONDS)->deleteDatabase($db->database);
        } catch (MysqlDatabaseInUseException $e) {
            abort(new JsonResponse(['message' => $e->getMessage(), 'code' => MysqlDatabaseInUseException::CODE], 409));
        }
        foreach ($user->mysqlUsers as $dbuser) {
            $mysql->privileges()->revokeAllOnDatabase($dbuser->user, $db->database);
        }
        // The phpMyAdmin account holds every database of the project, and MySQL would apply a grant left here again to
        // a database created later under the same name.
        $mysql->privileges()->revokeAllOnDatabase(SsoAccount::nameFor($user), $db->database);
        $db->delete();

        return new MysqlDatabaseResource($db);
    }

    #[OA\Put(
        path: '/projects/{username}/mysql/databases/{dbname}/rename',
        summary: 'Rename a MySQL database',
        description: 'Renames one of a project\'s MySQL databases: copies its data, moves the grants of every project '
            .'MySQL user to the new name, updates the stored row and drops the old database. When the project\'s '
            .'WordPress runs on it, DB_NAME in its wp-config.php is set to the new name. Works for classic and '
            .'dind projects. Refuses the deploy-managed dind application database (<prefix>app) and a name another '
            .'database of the project already uses. A database of base tables only is renamed in one atomic step; one '
            .'that also holds views, triggers, routines or events is copied by a dump, and the project\'s MySQL users '
            .'lose access to the old name and have their open connections closed before the copy starts, so writes '
            .'made during it fail instead of being lost. Access is put back if the rename fails. Returns HTTP 202 '
            .'with the rename Task; poll `GET /tasks/{id}`.',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name'],
            properties: [new OA\Property(property: 'name', type: 'string', example: 'newname')],
        )),
        responses: [
            new OA\Response(response: 202, description: 'Rename accepted; `data` is the task to follow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project or database not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Project busy with another job, or a push of its staging pair is in progress', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * Saving a database under the name it already has (a form sent back unchanged) is nothing to do, as it is for a
     * MySQL user: it was refused as a name another database uses. Its task is answered already completed.
     */
    public function rename($username, $dbname, MysqlDatabaseRenameRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        $db = $this->databaseOr404($user, $dbname);

        $task = $this->queueWhenIdle($user, function () use ($user, $db, $request): Task {
            /** @var array{name: string} $params */
            $params = $request->validated();
            $newName = $user->qualifyMysqlDatabase($params['name']);

            if ($newName === $db->database) {
                $task = Task::start(
                    jobType: RenameMysqlDatabase::class,
                    queue: 'default',
                    username: $user->username,
                    details: ['action' => 'mysql_database_rename', 'from' => $db->database, 'to' => $newName],
                );
                $task->markCompleted();

                return $task;
            }

            $this->refuseUnusableName($user, $db, $newName);

            $task = Task::start(
                jobType: RenameMysqlDatabase::class,
                queue: 'default',
                username: $user->username,
                details: [
                    'action' => 'mysql_database_rename',
                    'from' => $db->database,
                    'to' => $newName,
                ],
            );
            RenameMysqlDatabase::dispatch($user->username, $db->database, $newName)->attachTask($task);

            return $task;
        });

        return TaskResource::make($task)->response()->setStatusCode(202);
    }

    #[OA\Post(
        path: '/projects/{username}/mysql/databases/{dbname}/import',
        summary: 'Import a SQL dump into a MySQL database',
        description: 'Loads a plain SQL file from the project home into one of the project\'s MySQL databases. '
            .'The file is read as the project\'s Linux account, so a link to a file that account cannot read fails; '
            .'every DEFINER in it is given to the project\'s own phpMyAdmin MySQL account (`sso_<username>`), which '
            .'runs the statements and holds the target database and nothing else while the import runs, so a statement '
            .'for another database, of this project or another, is refused; phpMyAdmin shows that database alone until '
            .'it ends. The file is left as it was, and an open phpMyAdmin session stays signed in. A file the account '
            .'cannot read fails the task naming it. A compressed dump must be unpacked first. A statement '
            .'MySQL rejects fails the task, and what ran before it stays in the database; `LOAD DATA LOCAL INFILE` is '
            .'one, since a dump reads no file of the server. The task log names the tables with their rows and the '
            .'warnings MySQL gave. Returns HTTP 202 with the import Task; poll `GET /tasks/{id}`.',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['file'],
            properties: [new OA\Property(
                property: 'file',
                type: 'string',
                example: '/home/alice/shop.sql',
                description: 'Plain SQL file inside the project home, absolute or relative to the home.',
            )],
        )),
        responses: [
            new OA\Response(response: 202, description: 'Import accepted; `data` is the task to follow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project or database not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Project busy with another job, or a push of its staging pair is in progress', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'No regular file at `file` inside the project home (`file_not_found`), or a compressed file such as a `.sql.gz` (`compressed_dump`)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function import(string $username, string $dbname, MysqlDatabaseImportRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        $db = $this->databaseOr404($user, $dbname);
        $task = $this->queueWhenIdle($user, fn (): Task => DatabaseImporter::queue($user, $db, $request->dumpFile($user)));

        return TaskResource::make($task)->response()->setStatusCode(202);
    }

    #[OA\Post(
        path: '/projects/{username}/mysql/databases/{dbname}/export',
        summary: 'Export a MySQL database to a gzip dump in the project home',
        description: 'Dumps one of a project\'s MySQL databases with the engine\'s database tools and writes it as '
            .'`~/exports/<database>-<UTC timestamp>.sql.gz`, owned by the project\'s account, readable by it alone and '
            .'counted against its disk use. A dump holds the application\'s data, so it starts at the modify permission '
            .'tier. Refused (409) while a deploy or another job runs on the project. Returns HTTP 202 with the export '
            .'Task; poll `GET /tasks/{id}`: its details carry `path`, `size_bytes` and `sha256` once it has finished.',
        security: [['bearerAuth' => []]],
        tags: ['MySQL Databases'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'dbname', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'table',
                    type: 'string',
                    example: 'wp_posts',
                    description: 'Only this table. Omitted: every table of the database.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 202, description: 'Export accepted; `data` is the task to follow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project or database not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Project busy with another job, or a push of its staging pair is in progress', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function export(string $username, string $dbname, MysqlDatabaseExportRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        $db = $this->databaseOr404($user, $dbname);
        $task = $this->queueWhenIdle($user, fn (): Task => DatabaseExporter::queue($user, $db, $request->table()));

        return TaskResource::make($task)->response()->setStatusCode(202);
    }

    private function databaseOr404(User $user, string $dbname): MysqlDatabase
    {
        /** @var ?MysqlDatabase $db */
        $db = $user->mysqlDatabases()->getQuery()->where('database', $user->qualifyMysqlDatabase($dbname))->first();
        if (! $db) {
            abort(new JsonResponse([
                'message' => 'MySQL database not found',
            ], 404));
        }

        return $db;
    }

    /**
     * 422 for a prefixed name MySQL reserves, cannot hold, another database of
     * the project already uses, or that only the deploy may own.
     */
    private function refuseUnusableName(User $user, MysqlDatabase $db, string $name): void
    {
        if (in_array(strtolower($name), self::RESERVED_NAMES, true)) {
            throw ProblemException::one('name', 'reserved_name', 'This database name is reserved by MySQL and cannot be used.');
        }

        if (strlen($name) > self::MAX_NAME_LENGTH) {
            throw ProblemException::one(
                'name',
                'name_too_long',
                'Database name with prefix exceeds '.self::MAX_NAME_LENGTH.' characters (MySQL limit). Current length: '.strlen($name).' characters.'
            );
        }

        if ($this->isManagedDatabase($user, $name) || $this->isManagedDatabase($user, $db->database)) {
            throw ProblemException::one(
                'name',
                'managed_database',
                "The application database '".AppDatabase::nameFor($user)."' is managed by the deploy and cannot be renamed."
            );
        }

        if ($user->mysqlDatabases()->getQuery()->where('database', $name)->exists()) {
            throw ProblemException::one('name', 'name_taken', 'Database with given name already exists.');
        }
    }

    /**
     * 422 for the database the site runs on. A rename already refuses the deploy's application database; a delete
     * drops the data as well, and the site answers 500 until the database is back, so it also refuses the one the
     * project's WordPress names in its wp-config.php.
     */
    private function refuseSiteDatabase(User $user, MysqlDatabase $db): void
    {
        if ($this->isManagedDatabase($user, $db->database)) {
            throw ProblemException::one(
                'database',
                'managed_database',
                "The application database '{$db->database}' is managed by the deploy and cannot be deleted."
            );
        }

        if (app(SiteDatabase::class)->nameOf($user) === $db->database) {
            throw ProblemException::one(
                'database',
                'managed_database',
                "The database '{$db->database}' is the one the project's WordPress runs on (DB_NAME in wp-config.php) "
                .'and cannot be deleted while the site uses it.'
            );
        }
    }

    /** The database AppDatabase::provision() recreates on every deploy. */
    private function isManagedDatabase(User $user, string $name): bool
    {
        if ($user->getTemplate() !== 'dind' && ! $user->hasGitProject()) {
            return false;
        }

        return $name === AppDatabase::nameFor($user);
    }

    /**
     * 409 while another job of the project is queued or running, a deploy holds
     * the account lock, or a push into its staging pair is queued or running.
     */
    private function assertIdle(User $user): void
    {
        Projects::assertNoPushInPair($user);
        ProjectIdle::assert($user);
    }

    /**
     * @param  callable(): Task  $queue
     */
    private function queueWhenIdle(User $user, callable $queue): Task
    {
        Projects::assertNoPushInPair($user);

        return ProjectIdle::queue($user, $queue);
    }
}
