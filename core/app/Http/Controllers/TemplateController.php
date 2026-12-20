<?php

namespace App\Http\Controllers;

use App\Http\Requests\TemplateCreateRequest;
use App\Http\Resources\TaskResource;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Template\TemplateCreation;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Lib\Backup\Template\TemplateRemoval;
use App\Models\BackupContainer;
use App\Models\Task;
use App\OpenApi\ApiDefinitions;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * Named templates in a backup store: a whole project written under `templates/<name>/` with its manifest, which any
 * engine with a store at the same location and prefix reads, restores and deletes. No row of this engine records one.
 * Only an unscoped token reaches these routes.
 */
class TemplateController extends Controller
{
    #[OA\Post(
        path: '/projects/{username}/templates',
        summary: 'Write a project into a backup store as a named template',
        description: 'Captures the whole project, as a backup does (its files, every database, a container\'s volumes '
            .'and ~/.panelalpha), into `[<store prefix>/]templates/<name>/` of the store `container` names, with '
            .'manifest.json written last, and answers 202 with the task. A suspended project is written as it is. The '
            .'template is standalone: no backup row of this engine records it, and deleting the project, the backup '
            .'retention and the project\'s tokens never touch it; only DELETE '
            .'/backup-containers/{container}/templates/{name} removes it. `name` is 1-64 lowercase letters, digits, - '
            .'and _, starting and ending with a letter or a digit, and not digits only (422 `template_name_invalid`). A '
            .'name that already holds anything in that store is refused with 409 `template_exists` when the call is '
            .'made and again when the task starts: a template is never overwritten. So is a project with PostgreSQL '
            .'databases, with 409 `template_pgsql_unsupported`: a project made from the template could not be given '
            .'the PostgreSQL users that sign in to them. The finished task carries '
            .'`details.container_id`, `name` and `size_bytes`; a failed one removes what it uploaded and carries '
            .'`details.error_code` when the reason has one: `template_exists` (the name was taken by the time the task '
            .'started), `template_busy`, `template_pgsql_unsupported`, `store_unreachable`. The manifest '
            .'holds the project\'s secrets and is not on the task: GET /backup-containers/{container}/templates/{name} '
            .'reads it. Only an unscoped token may call this. GET /system/info lists `backup_templates` in `features`.',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['container', 'name'],
            properties: [
                new OA\Property(property: 'container', type: 'string', example: '1', description: 'The backup container\'s id or name.'),
                new OA\Property(property: 'name', type: 'string', example: 'wp-shop', description: 'The template\'s name in that store.'),
            ],
        )),
        tags: ['Backups'],
        x: ['mcp-description' => 'Writes the whole project (files, every database, volumes, a container\'s ~/.panelalpha) '
            .'into a backup store as a named template, which any engine attached to the same store and prefix can '
            .'restore into a new project (project_create with source {"type": "template", "container", "name"}) or '
            .'fill an empty one with. A name that already holds anything is refused with 409 template_exists, a project '
            .'with PostgreSQL databases with 409 template_pgsql_unsupported. Answers '
            .'a task; task_get shows size_bytes once it completes, and template_get reads the manifest. Refused 403 for a '
            .'project-scoped token.'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 202, description: 'Template creation queued: the task', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: '`template_exists`, `template_busy`, `template_pgsql_unsupported`, `backup_container_read_only` for a read-only store, or the project is busy', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error, `template_name_invalid` or `container_not_found`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 502, description: '`store_unreachable`: the store could not be read', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(string $username, TemplateCreateRequest $request, TemplateCreation $creation): JsonResponse
    {
        $project = $this->projectOr404($username);

        return $this->accepted($creation->queue($project, $request->backupContainer(), $request->templateName()));
    }

    #[OA\Get(
        path: '/backup-containers/{container}/templates',
        summary: 'List the templates in a backup store',
        description: 'Every folder under the store\'s `templates/`, by name, read from the store itself, so a template '
            .'another engine wrote is listed too. `complete` is false for a folder without manifest.json, such as one a '
            .'failed write left; `size_bytes` is what the folder holds. `encryption` is null for a manifest with plain secret '
            .'values, or {cipher, key_fingerprint, readable} for one sealed with a backup key, as the inspect answers '
            .'it: each manifest is read once for it, so the list costs one small read per template beside the listing. '
            .'A template whose manifest this engine does not take is still listed, with `error` (`manifest_invalid` or '
            .'`manifest_schema_unsupported`) and a null `encryption`. Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Lists the templates in a backup store (by its id or name), read from the store, with each one\'s size, whether its manifest is there and `encryption`: null for plain secret values, or {cipher, key_fingerprint, readable}, where readable says whether this engine holds the backup key a restore needs. Refused 403 for a project-scoped token.'],
        parameters: [new OA\Parameter(name: 'container', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'The backup container\'s id or name.')],
        responses: [
            new OA\Response(response: 200, description: 'The templates', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/BackupTemplateSummary'))],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Backup container not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 502, description: '`store_unreachable`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function index(string $container, StoredBackups $stored): JsonResponse
    {
        return new JsonResponse(['data' => self::library($stored)->list($this->containerOr404($container))]);
    }

    #[OA\Get(
        path: '/backup-containers/{container}/templates/{name}',
        summary: 'Inspect a template in a backup store',
        description: 'Reads the template\'s manifest.json from the store and checks it as untrusted input: its schema, '
            .'its size (at most 8 MB) and item count (at most 256), and every name, path and checksum in it. Answers '
            .'its name, store, size, the time it was written, the manifest without its secret values (MySQL password '
            .'hashes, env values, app logins and the like: `{"hidden": true}` in place of each in a plain manifest, '
            .'`{"encrypted": true}` in one sealed with a backup key), `encryption` (null, or {cipher, key_fingerprint, readable}), `items_present` (the items in the folder at the size the manifest lists) '
            .'and `missing` (the rest). 404 `template_not_found` when the folder has no manifest; 422 `manifest_invalid` '
            .'for one this engine does not take. Refused with 403 for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Shows a template in a backup store: its manifest (runtime, databases, WordPress and WooCommerce versions, items with checksums; secret values are never returned: {"hidden": true} in a plain manifest, {"encrypted": true} in one sealed with a backup key, where encryption.readable says whether this engine holds that key), size, and which items are present or missing. 404 template_not_found, 422 manifest_invalid. Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'container', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'The backup container\'s id or name.'),
            new OA\Parameter(name: 'name', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The template', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', ref: '#/components/schemas/BackupTemplate')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: '`template_not_found`, or the backup container does not exist', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: '`manifest_invalid`, or `manifest_schema_unsupported` for a manifest a later engine wrote', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 502, description: '`store_unreachable`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function show(string $container, string $name, StoredBackups $stored): JsonResponse
    {
        return new JsonResponse(['data' => self::library($stored)->find($this->containerOr404($container), $name)->toArray()]);
    }

    #[OA\Delete(
        path: '/backup-containers/{container}/templates/{name}',
        summary: 'Delete a template from a backup store',
        description: 'Deletes the template\'s items, then its manifest, then its folder, as a task: answered 202 with '
            .'the task. Any engine attached to the store may delete it, whichever engine wrote it. A folder a failed '
            .'write left without a manifest is deleted the same way. 404 `template_not_found` when the name holds '
            .'nothing; 409 `template_busy` while a create or delete of it runs, `template_in_use` while a project is being made '
            .'or filled from it. This cannot be undone. Refused with 403 '
            .'for a token scoped to some projects.',
        security: [['bearerAuth' => []]],
        tags: ['Backups'],
        x: ['mcp-description' => 'Deletes a template from a backup store, its items first and its manifest last; no engine can restore it afterwards, and this cannot be undone. Ask the operator to confirm first. Answers a task. Refused 403 for a project-scoped token.'],
        parameters: [
            new OA\Parameter(name: 'container', in: 'path', required: true, schema: new OA\Schema(type: 'string'), description: 'The backup container\'s id or name.'),
            new OA\Parameter(name: 'name', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 202, description: 'Delete queued: the task', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 403, description: 'The caller\'s token is scoped to some projects', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: '`template_not_found`, or the backup container does not exist', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: '`template_busy`, `template_in_use`, or `backup_container_read_only` for a read-only store', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 502, description: '`store_unreachable`', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(string $container, string $name, TemplateRemoval $removal): JsonResponse
    {
        return $this->accepted($removal->queue($this->containerOr404($container), $name));
    }

    private function accepted(Task $task): JsonResponse
    {
        return TaskResource::make($task)->response()->setStatusCode(202);
    }

    /** The request waits on the store, so its reads have a short deadline. */
    private static function library(StoredBackups $stored): TemplateLibrary
    {
        return new TemplateLibrary($stored->withDeadline());
    }

    private function containerOr404(string $container): BackupContainer
    {
        return BackupContainer::findByIdOrName($container)
            ?? abort(new JsonResponse(['message' => 'Backup container not found'], 404));
    }
}
