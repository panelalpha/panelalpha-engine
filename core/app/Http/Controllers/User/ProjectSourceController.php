<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProjectSourceSetRequest;
use App\Http\Responses\AcceptedTask;
use App\Lib\Project\Create\ProjectSourceSetter;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * PUT /projects/{username}/source: give a project that exists the source it
 * deploys from, in the shape POST /projects takes, and deploy it or copy it in.
 */
class ProjectSourceController extends Controller
{
    #[OA\Put(
        path: '/projects/{username}/source',
        summary: 'Set the source a project deploys from, and deploy it',
        description: 'Takes the `source` object POST /projects takes, for a container project that exists, and '
            .'`build` beside it. **git**: for a project created without a source that has not run an '
            .'application yet (409 `source_already_attached` when it already deploys from git, '
            .'`project_not_eligible` when it is php_hosting or already runs an application); `url` may be an SSH '
            .'remote with `auth: {"type": "deploy_key", "key": "vault:<key>"}`. The repository is checked before '
            .'anything is stored, as on create. **archive**: `upload_id` (POST /uploads), `url` (downloaded by the '
            .'deploy) or `path` (a file already in the project home, e.g. /project/app.zip). It replaces the files '
            .'in ~/project and deploys them; refused with 409 on a php_hosting project and on one that deploys from '
            .'git. **project**: `from` (another project on this engine, of the same kind; it may be suspended) and '
            .'`copy_databases` (default true) fill a project that holds nothing yet with a copy of it: a PHP hosting '
            .'project whose every document root holds only the placeholder index.html, or a container project with no '
            .'source that has never run an application (else 409 `project_not_empty` / `project_not_eligible`). The '
            .'project keeps its name, domains, limits and settings; it takes the files, new databases and users under '
            .'its own prefix (409 `database_exists` when one of those names is taken), the source\'s document root '
            .'under its own domain, and a WordPress pointed at its databases and main domain. A failed copy leaves the '
            .'project empty again, with the reason in the task\'s `details.error`. 422 on `source.from`: '
            .'`source_project_not_found`, `source_is_target`, `source_kind_mismatch`; 422 `copy_pgsql_unsupported` on '
            .'`source.copy_databases` for a source with PostgreSQL databases, which a fill does not copy (send '
            .'`copy_databases` false to fill with the files alone). `build` is not sent with it. '
            .'**template**: `container` and `name` fill a project that holds nothing yet, by the same rules, from a '
            .'template in a backup store of the same kind (422 `source_kind_mismatch` on `source.name`, '
            .'`template_not_found`, `manifest_invalid`, `restore_into_pgsql_unsupported`); `wordpress` {admin_user, admin_email, admin_password} is '
            .'required for a WordPress template. The project keeps its name, domains, limits and settings and takes the '
            .'template\'s files, databases under its own prefix, ~/.panelalpha for a container, and new WordPress salts; '
            .'a failed fill puts it back to empty. Only an unscoped token may send it (`details.action` `fill_from_template`). '
            .'**backup**: `container`, `project` and `backup` fill a project that holds nothing yet, by the same rules, '
            .'from a project\'s backup in a backup store, whichever engine wrote it (422 on `source.backup`: '
            .'`source_kind_mismatch`, `stored_backup_not_found`, `manifest_invalid`, `manifest_schema_unsupported`, '
            .'`backup_not_whole`, `manifest_incomplete`, `backup_items_missing`, `restore_into_pgsql_unsupported`). Its WordPress keeps its users, keys '
            .'and salts and no administrator is set; a failed fill puts the project back to empty. Only an unscoped '
            .'token may send it (`details.action` `fill_from_backup`). A template or a backup whose secret values are '
            .'sealed with a backup key this engine does not hold is refused 409 `backup_key_mismatch` on `source.name` '
            .'or `source.backup`, with the `key_fingerprint` it needs, and the project stays empty. The task of a template or backup fill carries '
            .'`details.domain` and, when it fails, `details.error_code` with the codes POST /projects lists, and '
            .'`project_not_empty` when the project stopped being empty before the task ran. '
            .'`build.env_vars` are merged onto the project\'s own (null clears them); `build.recipe` is '
            .'stored for later deploys that name none, and `build.stages` apply to this deploy only. Answers 202 with the deploy task, followed like a create '
            .'(`details.action` `attach_source`, `deploy_archive` or `attach_copy`); 409 with `task_id` while another '
            .'deploy or task of the project is queued or running, or the source is being copied, staged or pushed. '
            .'Refusals name the field as sent (`source.url`, `build.env_vars`).',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['source'],
            properties: [
                new OA\Property(property: 'source', ref: '#/components/schemas/ProjectSourceSet'),
                new OA\Property(property: 'build', ref: '#/components/schemas/ProjectBuild'),
            ],
        )),
        responses: [
            new OA\Response(response: 202, description: 'Source stored and its deploy queued: the task, with `data.inspection` for a git source', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The project cannot take this source, or a deploy of it is queued or running', content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error, with `problems[].field` as sent', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'The project could not be locked to start the deploy'),
        ],
        x: ['mcp-description' => 'Sets the source of an existing project and deploys it. Same source object as '
            .'project_create: git {url, branch, auth} for a container project created without a source, archive '
            .'{upload_id | url | path}, which replaces a container project\'s ~/project, or project {from, '
            .'copy_databases}, which fills a project that holds nothing yet with a copy of another project of the '
            .'same kind on this engine (a suspended one too), or template {container, name, wordpress?}, which fills an '
            .'empty project from a template in a backup store, or backup {container, project, backup}, which fills an '
            .'empty project from a project\'s backup in a backup store, whichever engine wrote it. Answers a task id; '
            .'follow it with task_get.'],
    )]
    public function update(string $username, ProjectSourceSetRequest $request, ProjectSourceSetter $setter): JsonResponse
    {
        return AcceptedTask::of($setter->set($this->projectOr404($username), $request->sourceInput()));
    }
}
