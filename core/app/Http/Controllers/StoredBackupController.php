<?php

namespace App\Http\Controllers;

use App\Lib\Backup\Stored\ProjectBackupCatalog;
use App\Lib\Backup\Stored\StoredBackups;
use App\Models\BackupContainer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * The backups projects filed in a backup store, read from the store by their manifests: another engine attached to the
 * same store and prefix may have written them, and this engine has no row for those. They are only read here; POST
 * /projects and PUT /projects/{username}/source restore one. Only an unscoped token reaches these routes.
 */
class StoredBackupController extends Controller
{
    #[OA\Get(
        path: '/backup-containers/{container}/stored-backups',
        summary: 'List the project backups a backup store holds',
        description: 'Every backup under `[<store prefix>/]<project>/<backup id>/` that has a manifest.json, read from '
            .'the store itself, so a backup another engine wrote, or one whose engine is gone, is listed beside this '
            .'engine\'s own. `project` narrows the list to one project\'s folder (422 `project_name_invalid`). A folder '
            .'without a manifest, as backups were written before manifests existed, is not listed, and neither are '
            .'templates (GET /backup-containers/{container}/templates). A backup whose manifest this engine does not '
            .'take is listed with `error` (`manifest_invalid` or `manifest_schema_unsupported`) and nulls. `encryption` '
            .'is null for a manifest with plain secret values, else {cipher, key_fingerprint, readable}: whether this '
            .'engine holds the backup key it was sealed with. The store is '
            .'listed and one manifest read per backup, so name `project` on a large store. Nothing is written to the '
            .'store. Refused with 403 for a token scoped to some projects. GET /system/info lists '
            .'`backup_source_stored` in `features`.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Lists the project backups a backup store holds (by the store\'s id or name), read from '
            .'the store by their manifests, so backups another engine wrote are listed too: project, backup id, when '
            .'it was taken, kind, contents, size and runtime. Pass `project` to list one project\'s. Restore one with '
            .'project_create and source {"type": "backup", "container", "project", "backup"}. Refused 403 for a '
            .'project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'container', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'The backup container\'s id or name.'),
            new OA\Parameter(name: 'project', in: 'query', required: false, schema: new OA\Schema(type: 'string'), description: 'Only this project\'s backups: the name the project had on the engine that wrote them.'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The backups, by project and backup id', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/StoredBackupSummary'))],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Backup container not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: '`project_name_invalid`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 502, description: '`store_unreachable`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(string $container, Request $request, StoredBackups $backups): JsonResponse
    {
        $project = $request->query('project');

        return new JsonResponse(['data' => self::catalog($backups)->list($this->containerOr404($container), is_string($project) && $project !== '' ? $project : null)]);
    }

    #[OA\Get(
        path: '/backup-containers/{container}/stored-backups/{project}/{backup}',
        summary: 'Inspect a project backup in a backup store',
        description: 'Reads the manifest.json of `[<store prefix>/]<project>/<backup id>/` and checks it as untrusted '
            .'input: its schema, its size (at most 8 MB) and item count (at most 256), every name, path and checksum in '
            .'it, and that it describes this project and backup. `project` is a project name and `backup` a number; '
            .'nothing else is ever read. Answers the manifest without its secret values (MySQL, FTP and SFTP password '
            .'hashes, env values, the app login and database password, certificate files, the site password hash): each is '
            .'shown as `{"hidden": true}` in a plain manifest and `{"encrypted": true}` in one sealed with a backup key, '
            .'whether or not this engine holds the key; `encryption` is null or {cipher, key_fingerprint, readable}. Also `items_present` (the items in the folder at the size the manifest lists) and `missing` '
            .'(the rest), with `restorable` and, when it is false, `refusal` {code, message}: `backup_not_whole` for a '
            .'backup of the files or the databases alone, `manifest_incomplete` when it was written without a section '
            .'a restore reads, `backup_items_missing`, `restore_into_pgsql_unsupported` for one holding PostgreSQL databases, or `backup_key_mismatch` when this engine does not hold the key. 404 `stored_backup_not_found` when the folder has no manifest, '
            .'which includes every backup written before manifests existed; 422 `manifest_invalid` (a sealed value that '
            .'was changed or does not open with the key included), or '
            .'`manifest_schema_unsupported` for one a later engine wrote. No backup row of this engine is read or '
            .'changed. Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Shows one project backup in a backup store, read from its manifest: the project it was '
            .'taken of (runtime, domains, databases, WordPress version; secret values are never returned: {"hidden": true} in a plain manifest, {"encrypted": true} in one sealed with a backup key), its items '
            .'with checksums, which are present or missing, and whether a project can be made from it (`restorable`, '
            .'`refusal`; `encryption.readable` says whether this engine holds the key). 404 stored_backup_not_found, 422 manifest_invalid. Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'container', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'The backup container\'s id or name.'),
            new OA\Parameter(name: 'project', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'The name the project had on the engine that wrote the backup.'),
            new OA\Parameter(name: 'backup', in: 'path', required: true, schema: new OA\Schema(type: 'integer'), description: 'The backup\'s id on that engine, as the list gives it.'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The backup', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/StoredBackup')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: '`stored_backup_not_found`, or the backup container does not exist', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: '`manifest_invalid` or `manifest_schema_unsupported`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 502, description: '`store_unreachable`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $container, string $project, string $backup, StoredBackups $backups): JsonResponse
    {
        $stored = self::catalog($backups)->find($this->containerOr404($container), $project, $backup);

        return new JsonResponse(['data' => [
            ...$stored->toArray(),
            ...$stored->summary(),
            'restorable' => $stored->refusal() === null,
            'refusal' => $stored->refusal(),
        ]]);
    }

    /** The request waits on the store, so its reads have a short deadline. */
    private static function catalog(StoredBackups $backups): ProjectBackupCatalog
    {
        return new ProjectBackupCatalog($backups->withDeadline());
    }

    private function containerOr404(string $container): BackupContainer
    {
        return BackupContainer::findByIdOrName($container)
            ?? abort(new JsonResponse(['message' => 'Backup container not found'], 404));
    }
}
