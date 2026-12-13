<?php

namespace App\Http\Controllers;

use App\Http\Requests\BackupContainerStoreRequest;
use App\Http\Requests\BackupContainerUpdateRequest;
use App\Http\Resources\BackupContainerCollection;
use App\Http\Resources\BackupContainerResource;
use App\Jobs\DeleteBackupContainer;
use App\Lib\Backup\ContainerRemoval;
use App\Lib\Backup\StorageProbe;
use App\Models\BackupContainer;
use App\Models\Task;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use RuntimeException;

class BackupContainerController extends Controller
{
    private const CREDENTIALS_DESCRIPTION = 'The keys the driver takes; any other key is refused. '
        .'s3: access_key_id and secret_access_key (required), region, endpoint, use_path_style_endpoint, prefix. '
        .'ftp and ftps: host and username (required), password, port. '
        .'sftp: host and username (required), password, private_key, passphrase, port. '
        .'secret_access_key, password, private_key and passphrase also take a `vault:<key>` reference to a global vault '
        .'entry in place of the secret. Not used by local.';

    private const READ_ONLY_DESCRIPTION = 'A read-only store is only read from: listing, inspecting, downloading and '
        .'restoring its backups and templates work, and everything that would write into it or delete from it is '
        .'refused with 409 `backup_container_read_only` (a backup, a schedule, a template create or delete, a backup '
        .'delete, deleting a project whose backups are in it). Its connection test lists the location and writes nothing.';

    #[OA\Get(
        path: '/backup-containers',
        summary: 'List backup containers',
        security: [['bearerAuth' => []]],
        tags: ['Backup Containers'],
        responses: [
            new OA\Response(response: 200, description: 'List of backup containers', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/BackupContainer'))],
            )),
        ],
    )]
    public function index(Request $request): BackupContainerCollection
    {
        /** @var Collection<array-key, BackupContainer> $containers */
        $containers = BackupContainer::query()
            ->orderBy('name')
            ->get();

        return new BackupContainerCollection($containers);
    }

    #[OA\Get(
        path: '/backup-containers/{id}',
        summary: 'Get a backup container',
        security: [['bearerAuth' => []]],
        tags: ['Backup Containers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Backup container', content: new OA\JsonContent(ref: '#/components/schemas/BackupContainer')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $id): BackupContainerResource
    {
        /** @var BackupContainer $container */
        $container = BackupContainer::findOrFail(self::recordId($id));

        return new BackupContainerResource($container);
    }

    #[OA\Post(
        path: '/backup-containers',
        summary: 'Create a backup container',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['name', 'driver', 'location'],
            properties: [
                new OA\Property(property: 'name', type: 'string', maxLength: 255),
                new OA\Property(property: 'driver', type: 'string', enum: ['local', 's3', 'ftp', 'ftps', 'sftp']),
                new OA\Property(property: 'location', type: 'string'),
                new OA\Property(property: 'credentials', description: self::CREDENTIALS_DESCRIPTION, type: 'object', nullable: true),
                new OA\Property(property: 'read_only', type: 'boolean', description: self::READ_ONLY_DESCRIPTION.' Default false. A read-only store never becomes the default one.'),
            ],
        )),
        tags: ['Backup Containers'],
        responses: [
            new OA\Response(response: 201, description: 'Backup container created', content: new OA\JsonContent(ref: '#/components/schemas/BackupContainer')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(BackupContainerStoreRequest $request): BackupContainerResource
    {
        /**
         * @var array{
         *   name: string,
         *   driver: string,
         *   location: string,
         *   credentials?: ?array
         * } $validated
         */
        $validated = $request->validated();

        try {
            /** @var BackupContainer $container */
            $container = BackupContainer::create([
                'name' => $validated['name'],
                'driver' => $validated['driver'],
                'location' => $validated['location'],
                'credentials' => $request->credentials(),
                'read_only' => $request->readOnly(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            self::refuseTakenName($validated['name'], null, $e);
        }
        $container->claimDefaultWhenNone();

        return new BackupContainerResource($container);
    }

    #[OA\Put(
        path: '/backup-containers/{id}',
        summary: 'Update a backup container',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'name', type: 'string', maxLength: 255),
                new OA\Property(property: 'driver', type: 'string', enum: ['local', 's3', 'ftp', 'ftps', 'sftp']),
                new OA\Property(property: 'location', type: 'string', description: 'A store that holds backups keeps its driver and location: changing either is refused with 409 `container_has_backups`, as its backups would no longer be found.'),
                new OA\Property(property: 'credentials', description: self::CREDENTIALS_DESCRIPTION, type: 'object', nullable: true),
                new OA\Property(property: 'default', type: 'boolean', description: 'Make this store the default one the host backs up into; the store that was the default stops being it. Read back as `default`. Refused with 409 `backup_container_read_only` for a read-only store.'),
                new OA\Property(property: 'read_only', type: 'boolean', description: self::READ_ONLY_DESCRIPTION.' Turning it on for the default store is refused with 409 `container_is_default`: make another store the default first. Backups and templates already in the store stay and can be restored, but not deleted, until it is turned off again.'),
            ],
        )),
        tags: ['Backup Containers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Backup container updated', content: new OA\JsonContent(ref: '#/components/schemas/BackupContainer')),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: '`container_has_backups`: the store holds backups, so its driver and location stay. `backup_container_read_only`: a read-only store cannot be the default one. `container_is_default`: the default store cannot be made read-only', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function update(string $id, BackupContainerUpdateRequest $request): BackupContainerResource
    {
        $container = BackupContainer::findOrFail(self::recordId($id));

        /**
         * @var array{
         *   name?: string,
         *   driver?: string,
         *   location?: string,
         *   credentials?: ?array,
         *   read_only?: bool
         * } $validated
         */
        $validated = $request->validated();

        foreach (['name', 'driver', 'location'] as $field) {
            if (array_key_exists($field, $validated)) {
                $container->{$field} = $validated[$field];
            }
        }
        $this->applyCredentials($container, $validated, $request);
        $container->read_only = $request->readOnly($container);

        try {
            $container->save();
        } catch (UniqueConstraintViolationException $e) {
            self::refuseTakenName((string) $container->name, $container->id, $e);
        }

        if ($request->makesDefault()) {
            $container->makeDefault();
        }

        return new BackupContainerResource($container);
    }

    /**
     * Requests sent together with one name all pass the unique rule before any of them writes; the index refuses all
     * but the first, and each of those gets the 422 the rule gives instead of a 500.
     *
     * @throws ValidationException
     */
    private static function refuseTakenName(string $name, ?int $ignoreId, UniqueConstraintViolationException $e): never
    {
        Validator::make(['name' => $name], ['name' => [Rule::unique('backup_containers', 'name')->ignore($ignoreId)]])->validate();

        throw $e;
    }

    /**
     * Sent credentials are normalised for the container's driver; a switch to `local` without any drops the old ones.
     *
     * @param  array{driver?: string, credentials?: ?array}  $validated
     */
    private function applyCredentials(BackupContainer $container, array $validated, BackupContainerUpdateRequest $request): void
    {
        if (array_key_exists('credentials', $validated)) {
            $container->credentials = $request->normalizeCredentials(
                $container->driver,
                $validated['credentials'],
            );
        } elseif (array_key_exists('driver', $validated) && $validated['driver'] === 'local') {
            $container->credentials = null;
        }
    }

    #[OA\Delete(
        path: '/backup-containers/{id}',
        summary: 'Delete a backup container',
        description: 'A store a project\'s enabled automatic backup schedule uses is refused with 409 naming the projects; a disabled schedule does not hold it and is removed with the store. A store that still holds backups is refused with 409 unless `delete_backups` is set, which removes the backups with the store (as an asynchronous task, answered 202 with a task_id). '
            .'A read-only store that holds backups is refused with 409 `backup_container_read_only` with or without `delete_backups`, as its backups are never deleted; one that holds none is removed and everything in its location stays. '
            .'With `delete_backups` the backups it holds go for good; this cannot be undone. Ask the operator to '
            .'confirm first.',
        security: [['bearerAuth' => []]],
        tags: ['Backup Containers'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(
                name: 'delete_backups',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Delete the store even though it holds backups, removing them too.',
                x: ['mcp-description' => 'Set to remove the store and its backups together; without it a non-empty store is refused with 409.'],
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Backup container deleted', content: new OA\JsonContent(ref: '#/components/schemas/BackupContainer')),
            new OA\Response(response: 202, description: 'Deletion of the container and its backups started', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'object'),
                    new OA\Property(property: 'task_id', type: 'string'),
                ],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'Container is in use: an enabled schedule uses it, it holds backups and delete_backups was not set, or it is read-only and holds backups (`backup_container_read_only`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function destroy(string $id, Request $request): BackupContainerResource|JsonResponse
    {
        $container = BackupContainer::findOrFail(self::recordId($id));
        $deleteBackups = filter_var($request->query('delete_backups'), FILTER_VALIDATE_BOOL);

        $projects = ContainerRemoval::projectsOnSchedule($container);
        if ($projects !== []) {
            return new JsonResponse([
                'message' => ContainerRemoval::scheduleRefusal($projects),
                'code' => ContainerRemoval::IN_USE,
            ], 409);
        }
        $inUse = ContainerRemoval::backupsInUse($container);
        if ($inUse !== []) {
            return new JsonResponse([
                'message' => ContainerRemoval::inUseRefusal($inUse),
                'code' => ContainerRemoval::IN_USE,
            ], 409);
        }

        $backups = $container->backups()->count();
        if ($backups === 0) {
            $container->deleteWithEmptyLocation();

            return new BackupContainerResource($container);
        }
        ContainerRemoval::assertBackupsDeletable($container, $backups);
        if (! $deleteBackups) {
            return new JsonResponse([
                'message' => ContainerRemoval::backupsRefusal($backups, 'delete_backups'),
                'code' => ContainerRemoval::HAS_BACKUPS,
            ], 409);
        }

        return $this->deleteWithBackups($container, $request);
    }

    /** Removes the container and its backups in a background task, answered 202 with its id. */
    private function deleteWithBackups(BackupContainer $container, Request $request): JsonResponse
    {
        $task = Task::start(
            jobType: DeleteBackupContainer::class,
            queue: 'default',
            username: null,
            details: ['container_id' => $container->id, 'action' => 'delete_container'],
        );
        DeleteBackupContainer::dispatch($container->id)->attachTask($task);

        return new JsonResponse([
            'data' => (new BackupContainerResource($container))->toArray($request),
            'task_id' => $task->id,
        ], 202);
    }

    #[OA\Post(
        path: '/backup-containers/{id}/test',
        summary: 'Test backup container connectivity',
        description: 'Writes and removes a probe file; for a read-only store it lists the location instead and writes nothing. A failure answers 422 with `message`: the driver, host and location, then the storage\'s own error, its secrets masked.',
        security: [['bearerAuth' => []]],
        tags: ['Backup Containers'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Connection test succeeded', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', properties: [new OA\Property(property: 'ok', type: 'boolean')], type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Connection test failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function test(string $id): JsonResponse
    {
        $container = BackupContainer::findOrFail(self::recordId($id));

        try {
            StorageProbe::check($container);
        } catch (RuntimeException $e) {
            return new JsonResponse([
                'message' => $e->getMessage(),
            ], 422);
        }

        return new JsonResponse(['data' => ['ok' => true]]);
    }
}
