<?php

namespace App\Http\Controllers\User;

use App\Exceptions\ProblemException;
use App\Http\Controllers\Controller;
use App\Http\Requests\BackupRestoreIntoRequest;
use App\Http\Requests\BackupRestoreRequest;
use App\Http\Requests\BackupStoreRequest;
use App\Http\Resources\BackupCollection;
use App\Http\Resources\BackupResource;
use App\Http\Resources\UserResource;
use App\Integrations\Storage\BackupStorage;
use App\Integrations\Storage\StorageUnavailableException;
use App\Jobs\CreateBackup;
use App\Jobs\DeleteBackup;
use App\Jobs\RestoreBackup;
use App\Lib\Backup\BackupUse;
use App\Lib\Project\ClassicAppType;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\ProjectRestore;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Models\Task;
use App\Models\User;
use App\OpenApi\ApiDefinitions;
use App\System\Project\Backup\ItemFilter;
use App\System\Projects;
use App\System\Services\Webserver\PhpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupController extends Controller
{
    #[OA\Get(
        path: '/projects/{username}/backups',
        summary: 'List backups for a project',
        description: 'The project\'s backups, newest first. Each carries `encryption`, how the secret values of its '
            .'manifest are sealed, as the engine recorded it when it wrote the manifest (no store is read): null for '
            .'plain, `{cipher, key_fingerprint, readable}` for one sealed with a backup key, or `{"recorded": false}` '
            .'for a backup written before the engine recorded this, which is unknown and not plain. A token scoped to '
            .'the project sees it too: a fingerprint names a key and is not one.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'kind', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['manual', 'scheduled'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of backups', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Backup'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(string $username, Request $request): BackupCollection|JsonResponse
    {
        $user = $this->projectOr404($username);

        $query = BackupRecord::query()
            ->where('user_id', $user->id)
            ->with(['container', 'items'])
            ->orderByDesc('created_at');

        $validated = $request->validate(['kind' => ['sometimes', 'in:manual,scheduled']]);
        if (isset($validated['kind'])) {
            $query->where('kind', $validated['kind']);
        }

        return new BackupCollection($query->get());
    }

    #[OA\Post(
        path: '/projects/{username}/backups',
        summary: 'Create a project backup',
        description: 'Supported for PHP hosting and DinD projects alike. On DinD the `databases` flag also controls the project volumes. A request that selects neither files nor databases, or only the databases of a PHP hosting project that has none, is refused with 422 `nothing_to_back_up`. A field not listed here is refused with 422 `unknown_field`.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'container', description: 'Backup container id or name; one that does not exist answers 422 `container_not_found`. Without it the default store is used (`default_backup_container` in GET /system/info); a host with no default answers 422 `no_default_container`. A read-only store answers 409 `backup_container_read_only`.', type: 'string'),
                new OA\Property(property: 'files', description: 'Include the project files (default true).', type: 'boolean'),
                new OA\Property(property: 'databases', description: 'Include the databases; on DinD this also includes the volumes (default true).', type: 'boolean'),
                new OA\Property(property: 'note', description: 'Free-form note shown with the backup.', type: 'string', nullable: true, maxLength: 255),
            ],
        )),
        tags: ['Backups'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 202, description: 'Backup accepted', content: new OA\JsonContent(ref: '#/components/schemas/Backup')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: ApiDefinitions::BUSY_RESPONSE.', or, for a PHP hosting project, the PHP webserver is being switched (problems[].code webserver_switching; nothing was queued, try again once it has ended)', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(string $username, BackupStoreRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);

        $this->assertIdle($user);

        $contents = $request->contents();
        if (! $contents['files'] && ! $contents['databases']) {
            throw ProblemException::one('files', 'nothing_to_back_up', 'Choose files or databases to back up.');
        }
        $this->refuseDatabasesOfNone($user, $contents['files']);

        $container = $request->backupContainer()
            ?? throw ProblemException::one('container', 'container_not_found', 'Backup container not found');
        $container->assertWritable("no backup of '{$user->username}' was taken into it");
        self::refuseWhileSwitchRebuilds($user);

        $backup = $this->startWhileIdle($user, function () use ($user, $container, $contents, $request): BackupRecord {
            $backup = BackupRecord::prepare($user, $container, 'api', $contents, $request->note());
            $task = Task::start(
                jobType: CreateBackup::class,
                queue: 'default',
                username: $backup->username,
                details: ['backup_id' => $backup->id, 'action' => 'backup', 'kind' => $backup->kind],
            );
            $backup->recordTask('backup', $task);
            CreateBackup::dispatch($backup->id)->attachTask($task);

            return $backup;
        });

        return (new BackupResource($backup->fresh(['container', 'items'])))
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Get(
        path: '/projects/{username}/backups/{id}',
        summary: 'Get a project backup',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Backup details', content: new OA\JsonContent(ref: '#/components/schemas/Backup')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $username, string $id): BackupResource|JsonResponse
    {
        $user = $this->projectOr404($username);

        $backup = $this->backupOr404($user, $id);

        return new BackupResource($backup);
    }

    #[OA\Post(
        path: '/projects/{username}/backups/{id}/restore',
        summary: 'Restore a project backup',
        description: 'Restores the whole backup, or the parts `only` names, or all but the parts `exclude` names; the two cannot be combined (422 on `only`). '
            .'Example: `{"confirm": true, "only": {"databases": ["shop"]}}` restores just that database. '
            .'A restore writes over the live project: the home is swapped for the backup\'s copy unless '
            .'`delete_existing_files` is false, and the databases it covers are replaced, so everything changed '
            .'since the backup is lost. This cannot be undone: ask the operator to confirm first and say what '
            .'will be overwritten.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['confirm'],
            properties: [
                new OA\Property(property: 'confirm', type: 'boolean'),
                new OA\Property(
                    property: 'only',
                    description: 'Restore only these parts. Not with `exclude`.',
                    allOf: [new OA\Schema(ref: '#/components/schemas/BackupRestoreFilter')],
                ),
                new OA\Property(
                    property: 'exclude',
                    description: 'Restore all but these parts. Not with `only`.',
                    allOf: [new OA\Schema(ref: '#/components/schemas/BackupRestoreFilter')],
                ),
                new OA\Property(property: 'delete_existing_files', description: 'Default true: swap the home for the restored copy. False extracts over the existing tree, on a PHP hosting project only: a container project whose files the restore puts back answers 422 `delete_existing_files_not_applicable`.', type: 'boolean'),
            ],
        )),
        tags: ['Backups'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'Restore accepted', content: new OA\JsonContent(ref: '#/components/schemas/Backup')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: ApiDefinitions::BUSY_RESPONSE.'. Backup is not completed. `backup_deleting`: a delete of this backup is queued or running. '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function restore(string $username, string $id, BackupRestoreRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);

        $backup = $this->backupOr404($user, $id);

        if ($backup->backupStatus() !== 'completed' || $backup->items->isEmpty()) {
            return $this->notCompleted();
        }

        if ($request->onlyNamesNothing()) {
            throw ProblemException::one('only', 'no_matching_items', 'The only filter names no part of the backup. '
                .'Name files, volumes or databases to restore, or leave only out to restore the whole backup.');
        }
        $only = $request->onlyFilter();
        $exclude = $request->excludeFilter();
        $this->assertVolumesApplicable($user, $only, $exclude);
        $this->assertFilterSelectsItems($backup, $only, $exclude);
        $this->assertFilterNamesHeldDatabases($backup, $only, $exclude);
        $deleteExistingFiles = $request->deleteExistingFiles();
        $this->assertFilesCanBeKept($user, $backup, $only, $exclude, $deleteExistingFiles);

        $this->assertIdle($user);
        // Checked and recorded under the lock the delete takes: a delete sent half a second after the restore passed its
        // check before the restore had recorded its task, and both were queued.
        BackupUse::locked($backup->id, function () use ($user, $id, $only, $exclude, $deleteExistingFiles, &$backup): void {
            $backup = $this->backupOr404($user, $id);
            $this->assertNoActiveTask($backup, 'delete', 'backup_deleting', 'This backup is being deleted, so it cannot be restored.');
            $this->startWhileIdle($user, function () use ($backup, $only, $exclude, $deleteExistingFiles): void {
                $backup->restore_details = [
                    'only' => $only,
                    'exclude' => $exclude,
                    'delete_existing_files' => $deleteExistingFiles,
                ];
                $backup->setRestoreStatus('pending');
                $backup->error = null;
                $backup->save();

                $task = Task::start(
                    jobType: RestoreBackup::class,
                    queue: 'default',
                    username: $backup->username,
                    details: ['backup_id' => $backup->id, 'action' => 'restore'],
                );
                $backup->recordTask('restore', $task);
                RestoreBackup::dispatch($backup->id, $only, $exclude, $deleteExistingFiles)->attachTask($task);
            });
        });

        return (new BackupResource($backup->fresh(['container', 'items'])))
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Post(
        path: '/projects/{username}/backups/{id}/restore-into',
        summary: 'Restore a project backup into a new project',
        description: 'Creates a new project of the source\'s kind and restores this backup into it, leaving the '
            .'project that owns the backup and its backups untouched. Each database in the backup is restored into a '
            .'new database of the new project, its name under the new project\'s prefix; a name that already exists '
            .'is refused with 409 `database_exists`. A PHP hosting backup: the main domain\'s directory and document '
            .'root move to the new domain, every MySQL user of the source is made again under the new prefix with a '
            .'password of its own, and a WordPress gets the new database and login in `wp-config.php`, its URLs '
            .'(`siteurl`, `home`, `WP_HOME`/`WP_SITEURL`) on the new domain, and loses a cache drop-in that names the '
            .'source\'s files. A container backup: files that hold the source\'s application database password get '
            .'the new project\'s login and domain, and a database beside the application\'s keeps the password of each '
            .'login that uses it, under the new prefix, with its names changed in the restored files and env vars; '
            .'one whose login does not sign in with mysql_native_password is refused with 422 '
            .'`restore_into_database_unsupported`, naming it. A backup holding PostgreSQL databases is restored only into '
            .'the project it was taken of, and refused with 422 `restore_into_pgsql_unsupported`. The account\'s '
            .'~/.panelalpha, where an application '
            .'keeps the settings it starts with, comes from the backup, or from the source\'s account as it is now '
            .'for a backup taken before backups held it, and a WordPress in the project\'s containers gets its '
            .'addresses on the new domain. What the restored files and dumps name of the source, its databases and '
            .'logins, deploy fields, environment, application database password, address and domain, is read from the '
            .'backup\'s manifest, as the source was when the backup was taken; a backup without a manifest is read from '
            .'the source as it is now. A manifest sealed with a backup key this engine does not hold is refused with '
            .'409 `backup_key_mismatch`, naming its `key_fingerprint`. `limits` and `settings` give the new project its '
            .'resource limits and hosting settings as POST /projects takes them (or the flat create\'s '
            .'`disk_space_limit`, `memory_limit`, `php_fpm_pool_settings`, ... instead of the objects), checked as '
            .'the new project\'s kind takes them; they are in force before the project is provisioned, so the restore '
            .'already runs inside them. A refused value names the field as sent. A backup larger than a positive disk '
            .'limit is refused with 422 `backup_exceeds_disk_limit` before anything is created. Answers 202 with the '
            .'new project and a `task_id`; poll `GET /projects/{new_username}` until `details.async_status.restore` '
            .'is `completed` or `failed`. A failed restore leaves the new project there, `failed` with the reason in '
            .'its error, to inspect or delete. GET /system/info lists `backup_restore_into` in `features` where this '
            .'call takes limits and settings (an engine without it may have the call and ignore them), and '
            .'`backup_restore_into_classic` where it restores PHP hosting backups and container backups with more '
            .'databases this way. CLI equivalent: '
            .'`php artisan project:backup:restore-into`.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['new_username'],
            properties: [
                new OA\Property(
                    property: 'new_username',
                    type: 'string',
                    example: 'shop2',
                    description: 'The new project\'s account name. It must be free on this engine.',
                ),
                new OA\Property(
                    property: 'domain',
                    type: 'string',
                    nullable: true,
                    description: 'The new project\'s main domain. Omitted, the engine allocates one.',
                ),
                new OA\Property(property: 'email', type: 'string', nullable: true),
                new OA\Property(property: 'limits', ref: '#/components/schemas/ProjectLimits'),
                new OA\Property(property: 'settings', ref: '#/components/schemas/ProjectCreateSettings'),
            ],
        )),
        tags: ['Backups'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'Restore accepted; the new project is in the body', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Backup is not completed, its manifest is sealed with a backup key this engine does not hold (`backup_key_mismatch`), a database or database user the new project would get already exists, or a delete of the backup is queued or running (`backup_deleting`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error, `backup_exceeds_disk_limit`, `backup_exceeds_mysql_databases_limit`, `restore_into_database_unsupported`, `restore_into_pgsql_unsupported`, `backup_has_no_files` (the backup holds no files) or `backup_has_no_database` (a WordPress backup without its database)', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function restoreInto(string $username, string $id, BackupRestoreIntoRequest $request, ProjectRestore $restore): JsonResponse
    {
        $user = $this->projectOr404($username);

        $backup = $this->backupOr404($user, $id);

        if ($backup->backupStatus() !== 'completed' || $backup->items->isEmpty()) {
            return $this->notCompleted();
        }
        $this->assertRestorableAsNewProject($user, $backup);

        $task = $request->answering(fn (): Task => $restore->queue($user, $backup, $request->newProjectInput()));

        return (new UserResource($restore->target()))
            ->additional(['task_id' => $task->id])
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Delete(
        path: '/projects/{username}/backups/{id}',
        summary: 'Delete a project backup',
        x: ['mcp-description' => 'Deletes this backup and the files it holds; that copy of the project cannot be '
            .'restored afterwards, and this cannot be undone. Ask the operator to confirm first.'],
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'Delete accepted', content: new OA\JsonContent(ref: '#/components/schemas/Backup')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: '`backup_container_read_only`: the backup is in a read-only store, so it stays. `backup_restoring`: a restore of this backup, or a restore of it into a new project, is queued or running. `backup_creating`: the backup is still being created. `backup_deleting`: a delete of this backup is already queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function destroy(string $username, string $id): JsonResponse
    {
        $user = $this->projectOr404($username);

        $backup = $this->backupOr404($user, $id);
        $backup->container?->assertWritable("backup {$backup->id} was not deleted");

        // Checked and recorded under one lock: five deletes sent together all passed the checks and queued five jobs.
        BackupUse::locked($backup->id, function () use ($user, $id, &$backup): void {
            $backup = $this->backupOr404($user, $id);
            $this->assertNoActiveTask($backup, 'restore', 'backup_restoring', 'This backup is being restored. Delete it after the restore has finished.');
            if (BackupUse::isRestoredInto($backup)) {
                abort(new JsonResponse([
                    'message' => 'This backup is being restored into a new project. Delete it after the restore has finished.',
                    'code' => BackupUse::RESTORING,
                ], 409));
            }
            $this->assertNoActiveTask($backup, 'backup', 'backup_creating', 'This backup is still being created. Delete it after it has finished.');
            $this->assertNoActiveTask($backup, 'delete', 'backup_deleting', 'This backup is already being deleted.');

            $backup->setDeleteStatus('pending');
            $backup->error = null;
            $backup->save();

            $task = Task::start(
                jobType: DeleteBackup::class,
                queue: 'default',
                username: $backup->username,
                details: ['backup_id' => $backup->id, 'action' => 'delete'],
            );
            $backup->recordTask('delete', $task);
            DeleteBackup::dispatch($backup->id)->attachTask($task);
        });

        return (new BackupResource($backup->fresh(['container', 'items'])))
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Get(
        path: '/projects/{username}/backups/{id}/items/{item}/download',
        summary: 'Download a backup item',
        description: 'Streams the stored object. Local containers serve the file directly (Range supported); S3 and FTP stream through the Engine. Available for PHP hosting and DinD projects. Answers 409 `backup_not_completed` while the backup is not completed, 404 when the backup or item is not this project\'s, 503 `backup_storage_unavailable` when the store does not answer.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'item', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Backup item stream: gzip archives and dumps, and `manifest.json` as JSON', content: new OA\MediaType(mediaType: 'application/gzip', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Backup is not completed, or `backup_deleting`: a delete of this backup is queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 416, description: 'A `Range` none of whose parts starts inside the item (local containers); `Content-Range` names its size', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: '`backup_storage_unavailable`: the S3 or FTP store did not answer, so whether the object is there is not known; the message names the cause', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function download(string $username, string $id, string $item, Request $request): BinaryFileResponse|StreamedResponse|JsonResponse
    {
        $user = $this->projectOr404($username);
        $backup = $this->backupOr404($user, $id);

        if ($backup->backupStatus() !== 'completed') {
            return $this->notCompleted();
        }
        // A delete answers 202 and queues its job, so the archive is still on the store until the job removes it.
        $this->assertNoActiveTask($backup, 'delete', 'backup_deleting', 'This backup is being deleted, so it cannot be downloaded.');

        $backupItem = $backup->items->firstWhere('id', self::recordId($item));
        if ($backupItem === null) {
            return new JsonResponse(['message' => 'Backup item not found'], 404);
        }

        $storage = $backup->container->storage();
        $remotePath = (string) $backupItem->remote_path;
        try {
            if (! $storage->exists($remotePath)) {
                return new JsonResponse(['message' => "Backup object not found: {$remotePath}"], 404);
            }
        } catch (StorageUnavailableException $e) {
            return self::storageUnavailable($e);
        }
        $filename = $username.'-backup-'.$backup->id.'-'.basename($remotePath);
        $localPath = $backup->container->localPath($remotePath);
        if ($localPath !== null) {
            $size = self::sizeOrNull($storage, $remotePath);
            if ($size !== null && self::rangeUnsatisfiable($request->headers->get('Range'), $request->headers->has('If-Range'), $size)) {
                return new JsonResponse(
                    ['message' => "The requested range is not satisfiable: the item has {$size} bytes."],
                    416,
                    ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes'],
                );
            }
            $response = response()->download($localPath, $filename);
            $response->headers->set('Content-Type', $backupItem->contentType());

            return $response;
        }

        try {
            $size = $storage->size($remotePath);
        } catch (StorageUnavailableException $e) {
            return self::storageUnavailable($e);
        }

        return response()->streamDownload(
            $this->streamBody($storage, $remotePath),
            $filename,
            [
                'Content-Type' => $backupItem->contentType(),
                'Content-Length' => (string) $size,
                'Accept-Ranges' => 'none',
            ],
        );
    }

    private static function storageUnavailable(StorageUnavailableException $e): JsonResponse
    {
        return new JsonResponse(['message' => $e->getMessage(), 'code' => StorageUnavailableException::CODE], 503);
    }

    /** The item's size as its storage reads it, or null when it cannot. */
    private static function sizeOrNull(BackupStorage $storage, string $key): ?int
    {
        try {
            return $storage->size($key);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * A byte range none of whose parts starts inside the item answers 416 (RFC 9110 14.4), which the file response does
     * not do on its own. A malformed or reversed range, or one under If-Range, is left to it, which ignores it.
     */
    public static function rangeUnsatisfiable(?string $range, bool $conditional, int $size): bool
    {
        if ($range === null || $conditional || preg_match('/^bytes=(.+)$/i', trim($range), $match) !== 1) {
            return false;
        }
        foreach (explode(',', $match[1]) as $spec) {
            $spec = trim($spec);
            if (preg_match('/^(\d+)-(\d*)$/', $spec, $bounds) === 1) {
                if ($bounds[2] !== '' && self::digitsBelow($bounds[2], $bounds[1])) {
                    return false;
                }
                if (self::digitsBelow($bounds[1], (string) $size)) {
                    return false;
                }

                continue;
            }
            if (preg_match('/^-(\d+)$/', $spec, $suffix) === 1) {
                if ($size > 0 && ltrim($suffix[1], '0') !== '') {
                    return false;
                }

                continue;
            }

            return false;
        }

        return true;
    }

    /** Whether one string of digits is the smaller number, at any length: a range may name more bytes than PHP counts. */
    private static function digitsBelow(string $digits, string $than): bool
    {
        $digits = ltrim($digits, '0');
        $than = ltrim($than, '0');

        return strlen($digits) !== strlen($than) ? strlen($digits) < strlen($than) : strcmp($digits, $than) < 0;
    }

    private function streamBody(BackupStorage $storage, string $remotePath): callable
    {
        return function () use ($storage, $remotePath): void {
            $stream = $storage->readStream($remotePath);
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        };
    }

    /**
     * A new project has nothing of its own, so a backup without the project's files would leave it empty while the
     * restore reported success, and a WordPress backup without its database would fail only once the new project
     * existed, its copied wp-config.php naming a database the new project does not own. Refused before the new project
     * is created; such a backup still restores into its own project.
     *
     * @throws ProblemException 422 `backup_has_no_files` or `backup_has_no_database`
     */
    private function assertRestorableAsNewProject(User $user, BackupRecord $backup): void
    {
        $types = $backup->items->map(static fn ($item): mixed => $item->details['type'] ?? null)->all();
        if (! in_array('files', $types, true)) {
            throw ProblemException::one(
                'backup',
                'backup_has_no_files',
                'This backup holds no files, so a new project restored from it would be empty. Restore it into its own project instead.',
            );
        }
        if (ClassicAppType::of($user) === ClassicAppType::WORDPRESS && ! in_array('database', $types, true)) {
            throw ProblemException::one(
                'backup',
                'backup_has_no_database',
                'This WordPress backup holds no database, so a new project restored from it could not run WordPress. Restore it into its own project instead.',
            );
        }
    }

    private function notCompleted(): JsonResponse
    {
        return new JsonResponse([
            'message' => 'Backup is not complete',
            'code' => 'backup_not_completed',
        ], 409);
    }

    private function assertVolumesApplicable(User $user, array $only, array $exclude): void
    {
        if ($user->project()->runsInDind()) {
            return;
        }

        if (($only['volumes'] ?? []) !== []) {
            throw ProblemException::one('only.volumes', 'volumes_not_applicable', 'A PHP hosting backup has no volumes.');
        }
        if (($exclude['volumes'] ?? []) !== []) {
            throw ProblemException::one('exclude.volumes', 'volumes_not_applicable', 'A PHP hosting backup has no volumes.');
        }
    }

    /**
     * Refused now rather than by the restore task, which would fail on the same empty selection. Only the items a
     * restore puts back count, as in the task: the manifest every backup has would let `exclude: {files: true}` pass
     * here for a backup of the files alone, and the restore of its databases then failed after a 202.
     */
    private function assertFilterSelectsItems(BackupRecord $backup, array $only, array $exclude): void
    {
        $filtered = ItemFilter::isNonEmpty($only) || ItemFilter::isNonEmpty($exclude);
        $restored = $backup->items->filter(static fn (BackupItem $item): bool => $item->isRestored())->values();
        if ($filtered && ItemFilter::select($restored, $only, $exclude)->isEmpty()) {
            throw ProblemException::one(
                ItemFilter::isNonEmpty($only) ? 'only' : 'exclude',
                'no_matching_items',
                'No backup items match the restore filter.',
            );
        }
    }

    private function assertFilterNamesHeldDatabases(BackupRecord $backup, array $only, array $exclude): void
    {
        $restored = $backup->items->filter(static fn (BackupItem $item): bool => $item->isRestored())->values();
        foreach (['only' => $only, 'exclude' => $exclude] as $field => $filter) {
            foreach (ItemFilter::unknownDatabases($restored, $filter) as $key => $names) {
                throw ProblemException::one(
                    "{$field}.{$key}",
                    'unknown_database',
                    'The backup holds no database named '.implode(', ', $names).'.',
                );
            }
        }
    }

    /**
     * A container project's files come back only by swapping ~/project for the backup's copy: a restore asked to keep
     * the files there was accepted, logged as keeping them, and swapped them anyway.
     */
    private function assertFilesCanBeKept(User $user, BackupRecord $backup, array $only, array $exclude, bool $deleteExistingFiles): void
    {
        if ($deleteExistingFiles || ! $user->project()->runsInDind()) {
            return;
        }
        $restored = $backup->items->filter(static fn (BackupItem $item): bool => $item->isRestored())->values();
        if (ItemFilter::select($restored, $only, $exclude)->contains(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === 'files')) {
            throw ProblemException::one(
                'delete_existing_files',
                'delete_existing_files_not_applicable',
                'A container project\'s files are restored by swapping ~/project for the backup\'s copy, so they cannot be '
                .'extracted over the files there now. Restore with delete_existing_files true, or leave the files out '
                .'with only or exclude.',
            );
        }
    }

    /** A 409 now rather than a queued task that fails: backup and restore stop the stack and need the deploy lock. */
    private function assertIdle(User $user): void
    {
        Projects::assertIdle($user);
    }

    /**
     * A backup of only the databases of a PHP hosting project that has none is refused here rather than queued to fail
     * in its job ("Nothing to back up"). A container project's volumes are known only to its Docker, so its job still
     * decides.
     */
    private function refuseDatabasesOfNone(User $user, bool $files): void
    {
        if ($files || $user->project()->runsInDind()
            || $user->mysqlDatabases()->exists() || $user->pgsqlDatabases()->exists()) {
            return;
        }

        throw ProblemException::one(
            'databases',
            'nothing_to_back_up',
            "'{$user->username}' has no databases, so a backup of only its databases would hold nothing. "
                .'Back up its files too, or create a database first.',
        );
    }

    /**
     * A 409 while this backup's last `$operation` task is still queued or running: a delete under a running restore
     * removes the files the restore reads, and a restore under a delete finds no backup, and either job then fails
     * after the API answered success.
     */
    private function assertNoActiveTask(BackupRecord $backup, string $operation, string $code, string $message): void
    {
        $taskId = ($backup->async_status ?? [])[$operation.'_task_id'] ?? null;
        $task = is_int($taskId) ? Task::query()->find($taskId) : null;
        if ($task !== null && ! $task->isTerminal()) {
            abort(new JsonResponse([
                'message' => $message,
                'code' => $code,
            ], 409));
        }
    }

    /**
     * Checks again and starts the task under the project's queue lock, so of two backups or restores sent at once only
     * one is queued and the other gets the 409; the check before it answers early without the lock.
     *
     * @template T
     *
     * @param  callable(): T  $start
     * @return T
     */
    private function startWhileIdle(User $user, callable $start): mixed
    {
        return app(ProjectRebuild::class)->whileIdle($user, function () use ($user, $start): mixed {
            Projects::assertIdle($user);

            return $start();
        });
    }

    /** The project's own backup with its container and items loaded, or a 404. */
    private function backupOr404(User $user, string $id): BackupRecord
    {
        $backup = BackupRecord::query()->find(self::recordId($id));
        if ($backup === null || $backup->user_id !== $user->id) {
            abort(new JsonResponse([
                'message' => 'Backup not found',
            ], 404));
        }

        $backup->loadMissing(['container', 'items']);

        return $backup;
    }

    /** A switch rebuilds each PHP hosting project under its deploy lock, which a backup queued meanwhile then fails on. */
    private static function refuseWhileSwitchRebuilds(User $user): void
    {
        if (PhpServer::servesUser($user)) {
            ProjectCreator::refuseWhileWebserverSwitches();
        }
    }
}
