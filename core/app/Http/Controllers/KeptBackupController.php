<?php

namespace App\Http\Controllers;

use App\Http\Requests\KeptBackupRestoreIntoRequest;
use App\Http\Resources\KeptBackupCollection;
use App\Http\Resources\KeptBackupResource;
use App\Http\Resources\UserResource;
use App\Lib\Backup\BackupUse;
use App\Lib\Backup\KeptBackupDeletion;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\KeptBackupSource;
use App\Models\Backup as BackupRecord;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * The backups a project delete kept (`keep_backups`), reached without a project. None of these routes names a project,
 * so a project-scoped token is refused on all of them, as on every engine-wide route: a deleted project's name may
 * belong to someone else's project by now.
 */
class KeptBackupController extends Controller
{
    #[OA\Get(
        path: '/backups/kept',
        summary: 'List the backups kept from deleted projects',
        description: 'The completed backups a project delete kept (`DELETE /projects/{username}` with `keep_backups`), '
            .'newest delete first. `project_username` narrows them to one deleted project\'s name. A project created '
            .'since under that name does not own them, and its own backups are not listed here. Refused with 403 for a '
            .'token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Lists the backups kept when projects were deleted with keep_backups, newest delete first; project_username narrows them to one deleted project\'s name. A project created later under that name does not own them. Each says when it expires (expires_at) and, in `encryption`, which backup key its manifest is sealed with: null for plain, {cipher, key_fingerprint, readable}, or {"recorded": false} when it was written before the engine recorded that (unknown, not plain). Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'project_username', in: 'query', required: false, schema: new OA\Schema(maxLength: 255, type: 'string'),
                description: 'Only the backups of the deleted project of this name.'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The kept backups', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/KeptBackup'))],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(Request $request): KeptBackupCollection
    {
        $validated = $request->validate(['project_username' => ['sometimes', 'string', 'max:255']]);

        $query = BackupRecord::query()
            ->kept()
            ->with(['container', 'items'])
            ->orderByDesc('project_deleted_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        if (isset($validated['project_username'])) {
            $query->where('username', $validated['project_username']);
        }

        return new KeptBackupCollection($query->get());
    }

    #[OA\Get(
        path: '/backups/kept/{id}',
        summary: 'Get a backup kept from a deleted project',
        description: 'One backup a project delete kept, with its items. A backup of a project that still exists is not '
            .'one: it answers 404 here. Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Shows one backup kept from a deleted project, with its items and when it expires. Refused 403 for a project-scoped token.'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'The kept backup', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/KeptBackup')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not a kept backup', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function show(string $id): KeptBackupResource
    {
        return new KeptBackupResource($this->keptOr404($id));
    }

    #[OA\Delete(
        path: '/backups/kept/{id}',
        summary: 'Delete a backup kept from a deleted project',
        description: 'Deletes the backup and the files it holds in its store, as a task: answered 202 with the backup '
            .'and `task_id`; the backup is gone once the task completes. A store that refuses keeps it, with '
            .'`async_status.delete` `failed` and the reason in `error`. Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Deletes a backup kept from a deleted project and the files it holds; that copy of the '
            .'deleted project can never be restored afterwards, and this cannot be undone. Ask the operator to confirm first.'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 202, description: 'Delete accepted', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', ref: '#/components/schemas/KeptBackup'),
                    new OA\Property(property: 'task_id', type: 'integer'),
                ],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not a kept backup', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: '`backup_container_read_only`: the backup is in a read-only store, so it stays. `backup_restoring`: a restore of it into a new project is queued or running. `backup_deleting`: a delete of it is already queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function destroy(string $id): JsonResponse
    {
        $backup = $this->keptOr404($id);
        // Checked and queued under the backup's lock: five deletes sent together queued five jobs.
        $task = BackupUse::locked($backup->id, function () use ($id): Task {
            $backup = $this->keptOr404($id);
            if (BackupUse::isRestoredInto($backup)) {
                abort(new JsonResponse([
                    'message' => 'This backup is being restored into a new project. Delete it after the restore has finished.',
                    'code' => BackupUse::RESTORING,
                ], 409));
            }
            if (BackupUse::isBeingDeleted($backup)) {
                abort(new JsonResponse([
                    'message' => 'This backup is already being deleted.',
                    'code' => BackupUse::DELETING,
                ], 409));
            }

            return KeptBackupDeletion::queue($backup);
        });

        return (new KeptBackupResource($backup->fresh(['container', 'items'])))
            ->additional(['task_id' => $task->id])
            ->response()
            ->setStatusCode(202);
    }

    #[OA\Post(
        path: '/backups/kept/{id}/restore-into',
        summary: 'Restore a backup kept from a deleted project into a new project',
        description: 'Creates a new project of the deleted project\'s kind and restores this backup into it, as '
            .'POST /projects/{username}/backups/{id}/restore-into restores a backup of a project that still exists: the '
            .'same body, checks and answer. What the deleted project was comes from what the backup recorded when the '
            .'project was deleted (its settings, environment, domains, databases, and its MySQL users with their '
            .'grants and password hashes), so its MySQL users are made again under the new prefix from that record. '
            .'Each database in the backup becomes a database of the new project under its prefix; a name that already '
            .'exists is refused with 409 `database_exists`. A PHP hosting backup: the main domain\'s directory and '
            .'document root move to the new domain, every MySQL user is made again with a password of its own and its '
            .'grants, and a WordPress is pointed at the new database, login and domain. A container backup: files that '
            .'hold the deleted project\'s application database password get the new project\'s login and domain, and '
            .'a database beside the application\'s keeps the password of each login that used it, under the new '
            .'prefix; one whose login did not sign in with mysql_native_password is refused with 422 '
            .'`restore_into_database_unsupported`, and one holding PostgreSQL databases with 422 '
            .'`restore_into_pgsql_unsupported`: they went with the project. The account\'s ~/.panelalpha, where an '
            .'application keeps the '
            .'settings it starts with, comes from the backup, and a WordPress in the project\'s containers gets its '
            .'addresses on the new domain; a container backup taken before backups held ~/.panelalpha is refused '
            .'with 409 `backup_without_account_config`, since the account that held it went with the project. '
            .'`limits` and `settings` are checked as the deleted project\'s kind '
            .'takes them, and a backup larger than a positive disk limit is refused with 422 '
            .'`backup_exceeds_disk_limit`. Answers 202 with the new project and a `task_id`; poll '
            .'`GET /projects/{new_username}` until `details.async_status.restore` is `completed` or `failed`. A failed '
            .'restore leaves the new project there, `failed` with the reason in its error, to inspect or delete. The '
            .'kept backup is left as it was. A backup whose record of the project cannot be read (written by a later '
            .'engine, or sealed with an APP_KEY changed since) is refused with 409. Refused with 403 for a token '
            .'scoped to some projects. GET /system/info lists `backup_kept_restore_into` in `features` where this '
            .'call exists. CLI equivalent: `php artisan backup:kept:restore-into`.',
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
        x: ['mcp-description' => 'Restores a backup kept from a deleted project into a new project, under a new name '
            .'and domain, as backup_restore_into does for a project that still exists; takes the same new_name, domain, '
            .'email, limits and settings. Answers with the new project and a task_id; poll project_get on the new name '
            .'until details.async_status.restore is completed or failed. A failed restore leaves the new project, '
            .'failed, to inspect or delete. Refused 403 for a project-scoped token.'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 202, description: 'Restore accepted; the new project is in the body', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Not a kept backup', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The backup\'s record of the project cannot be read, a container backup holds no ~/.panelalpha because it was taken before backups held it, a database or database user the new project would get already exists, or a delete of the backup is queued or running (`backup_deleting`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error, `backup_exceeds_disk_limit`, `backup_exceeds_mysql_databases_limit`, `restore_into_database_unsupported` or `restore_into_pgsql_unsupported`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function restoreInto(string $id, KeptBackupRestoreIntoRequest $request, ProjectRestore $restore): JsonResponse
    {
        $backup = $this->keptOr404($id);

        $task = $request->answering(
            fn (): Task => $restore->queueFrom(KeptBackupSource::of($backup), $backup, $request->newProjectInput())
        );

        return (new UserResource($restore->target()))
            ->additional(['task_id' => $task->id])
            ->response()
            ->setStatusCode(202);
    }

    private function keptOr404(string $id): BackupRecord
    {
        $backup = BackupRecord::query()->kept()->with(['container', 'items'])->find(self::recordId($id));

        return $backup ?? abort(new JsonResponse(['message' => 'Kept backup not found'], 404));
    }
}
