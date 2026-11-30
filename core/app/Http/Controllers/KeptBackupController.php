<?php

namespace App\Http\Controllers;

use App\Http\Resources\KeptBackupCollection;
use App\Http\Resources\KeptBackupResource;
use App\Lib\Backup\KeptBackupDeletion;
use App\Models\Backup as BackupRecord;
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
        x: ['mcp-description' => 'Lists the backups kept when projects were deleted with keep_backups, newest delete first; project_username narrows them to one deleted project\'s name. A project created later under that name does not own them. Each says when it expires (expires_at). Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'project_username', in: 'query', required: false, schema: new OA\Schema(type: 'string'),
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
        ],
    )]
    public function destroy(string $id): JsonResponse
    {
        $backup = $this->keptOr404($id);
        $task = KeptBackupDeletion::queue($backup);

        return (new KeptBackupResource($backup->fresh(['container', 'items'])))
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
