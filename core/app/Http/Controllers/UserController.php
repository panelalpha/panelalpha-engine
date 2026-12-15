<?php

namespace App\Http\Controllers;

use App\Auth\SystemProjects;
use App\Auth\TokenAbilities;
use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\DeployAlreadyRunningException;
use App\Exceptions\DeployBusyException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Http\Controllers\Concerns\StreamsNdjson;
use App\Http\Requests\ArchiveModeInput;
use App\Http\Requests\Concerns\PageNumber;
use App\Http\Requests\DeployPlanInput;
use App\Http\Requests\ProjectCreateRequest;
use App\Http\Requests\ProjectDeleteRequest;
use App\Http\Requests\ProjectListAllRequest;
use App\Http\Requests\ProjectSourceAttachRequest;
use App\Http\Requests\RecipeChoiceInput;
use App\Http\Requests\UserCloneRequest;
use App\Http\Requests\UserStoreRequest;
use App\Http\Requests\UserUpdateRequest;
use App\Http\Requests\UserVerifyNewUsernameRequest;
use App\Http\Resources\TaskResource;
use App\Http\Resources\UserCollection;
use App\Http\Resources\UserResource;
use App\Http\Responses\AcceptedTask;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployStatus;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Source\ArchiveImportMode;
use App\Lib\Domains\MainDomainRename;
use App\Lib\Findings\Hints\FindingPresenter;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\Create\ProjectCreation;
use App\Lib\Project\Create\ProjectSourceSetter;
use App\Lib\Project\CreateInspection;
use App\Lib\Project\LsphpSettingsChange;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Project\ProjectNameCheck;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\WorkloadChange;
use App\Models\User;
use App\OpenApi\ApiDefinitions;
use App\Rules\EnvVarKeys;
use App\Rules\EnvVarKeysNotReserved;
use App\Rules\EnvVarValues;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Cron;
use App\System\Project\Dind;
use App\System\Project\Dind\CpuLimitDeferred;
use App\System\Project\FileLogins;
use App\System\Project\PhpHosting;
use App\System\Project\Runtime;
use App\System\Project\StoredLimits;
use App\System\Services\Mysql\Logins as MysqlLogins;
use App\System\Services\Mysql\SsoAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserController extends Controller
{
    use StreamsNdjson;

    /** The limits a disk quota enforces. */
    private const QUOTA_LIMITS = ['disk_space_limit', 'inodes_limit'];

    /** How a create answers with what it found in the repository before cloning it. */
    private const INSPECTION_DOC = 'A public github.com repository with no git_token is inspected from its '
        .'file list before anything is created, by the detection POST /source/inspect runs, in '
        .'seconds. It refuses the create only for a `recipe` neither the repository nor this engine has (422 `recipe_unknown`); otherwise `data.inspection` carries `verdict` and `strategy`, '
        .'and when the repository may not deploy as it stands (`verdict` not_deployable, '
        .'placeholder or no_start_command) also `reason` and `suggestion`, which open the deploy '
        .'log as warnings. It is null when nothing was inspected: no git_repo, another host, a '
        .'token, or a file list that could not be read within 20 seconds.';

    /** What an archive deploy keeps of ~/project, in each mode. */
    private const ARCHIVE_MODE_DESCRIPTION = 'With `mode` replace (the default) ~/project becomes the archive: every '
        .'file the archive does not carry is removed, files the application wrote there included, and only its '
        .'volumes and its database survive. With `mode` overwrite the archive\'s files are written over those of '
        .'the same name and nothing else is removed. A single top-level directory is unwrapped in both.';

    #[OA\Get(
        path: '/projects',
        summary: 'List projects (paginated)',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 15, minimum: 1, maximum: 200)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of users', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/User')),
                    new OA\Property(property: 'meta', type: 'object'),
                    new OA\Property(property: 'links', type: 'object'),
                ],
            )),
        ],
    )]
    /**
     * @return UserCollection
     */
    public function index(Request $request)
    {
        $params = $request->validate([
            'per_page' => 'integer|min:1|max:200',
            'page' => PageNumber::rules(),
        ]);

        $query = $this->listedProjects();

        /** @var LengthAwarePaginator */
        $users = $query->paginate($params['per_page'] ?? 15)->withQueryString();

        return new UserCollection($users);
    }

    /**
     * The projects the caller's token reaches, without the system ones.
     *
     * @return Builder<User>
     */
    private function listedProjects(): Builder
    {
        return SystemProjects::forRequest()->unlist($this->reachedProjects());
    }

    /**
     * The projects the caller's token reaches, the system ones included.
     *
     * @return Builder<User>
     */
    private function reachedProjects(): Builder
    {
        $query = User::query()->with(['liveUser', 'stagingUser']);

        $projects = TokenAbilities::forCurrentRequest()->projects();
        if ($projects !== null) {
            $query->whereIn('username', $projects);
        }

        return $query;
    }

    #[OA\Get(
        path: '/projects/all',
        summary: 'List all projects (no pagination)',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'with_domain_names', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(
                name: 'include_system',
                in: 'query',
                required: false,
                description: 'Set to 1 to list the system projects too, each with `system: true` and the same `usage`, '
                    .'`disk` and `config` as every other entry; every other entry has `system: false`. Read-only: no other '
                    .'operation reaches a system project because of it. Only a token with no route and no project limit '
                    .'may ask; any other is refused with 403 and code `'.ProjectListAllRequest::NEEDS_FULL_TOKEN.'`.',
                schema: new OA\Schema(type: 'string', enum: ['0', '1', 'true', 'false'], default: '0'),
                x: ['mcp-hide' => true]
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Every project the token reaches; with include_system also the system projects, flagged `system: true`', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/User'))],
            )),
            new OA\Response(response: 403, description: 'include_system was asked for with a token limited to some routes or projects', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'message', type: 'string'),
                    new OA\Property(property: 'code', type: 'string', example: ProjectListAllRequest::NEEDS_FULL_TOKEN),
                    new OA\Property(property: 'problems', type: 'array', items: new OA\Items(type: 'object')),
                ],
            )),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function listAll(ProjectListAllRequest $request): UserCollection
    {
        $query = $request->includesSystem() ? $this->reachedProjects() : $this->listedProjects();

        if ($request->boolean('with_domain_names')) {
            $query->with('domains');
        }

        $users = $query->get();

        return new UserCollection($users);
    }

    #[OA\Post(
        path: '/projects',
        description: 'Creates a project and deploys it in the background: answers 202 with a task. Poll GET /tasks/{id} '
            .'until it is completed, failed or cancelled; the deploy log is teed into its task logs (GET '
            .'/tasks/{id}/logs, or the stream), and GET /projects/{username}/deploy-log keeps timings and history. '
            .'**The body is typed.** `source` says where the code comes from, and its `type` decides what else it takes '
            .'(schema ProjectSource): `none` an empty project (a container one waits for files), `git` a repository '
            .'(HTTPS, with an optional token; or an SSH remote with a deploy key from POST /vault/deploy-keys), '
            .'`archive` a .zip/.tar.gz from POST /uploads or a URL, `project` a copy of another project, `wordpress` a '
            .'php_hosting project with WordPress installed, `template` a project restored from a template in a backup '
            .'store (`container`, `name`; its runtime is the template\'s, and the body takes `name`, `domain.name`, '
            .'`email`, `limits` and `settings` beside it; `wordpress` {admin_user, admin_email, admin_password} is '
            .'required for a WordPress template; unscoped tokens only; a restore-into task, `details.action` '
            .'`create_from_template`, polled like the others; the new project never starts suspended), `backup` a project '
            .'restored from a project\'s backup in a backup store (`container`, `project`, `backup` as GET '
            .'/backup-containers/{container}/stored-backups lists them), read from its manifest whichever engine wrote it, '
            .'so a site comes back on another server or after its engine is lost: the same body fields as a template, '
            .'under the same name or another; its databases, logins and URL are pointed at the new project, its '
            .'WordPress keeps its users, keys and salts, and no administrator is set; 422 on `source.backup`: '
            .'`stored_backup_not_found`, `manifest_invalid`, `manifest_schema_unsupported`, `backup_not_whole` (a backup '
            .'of the files or the databases alone), `manifest_incomplete`, `backup_items_missing`, '
            .'`restore_into_pgsql_unsupported` (one holding PostgreSQL databases); unscoped tokens only; '
            .'`details.action` `create_from_backup`. A template or a backup whose manifest has its secret values sealed '
            .'with a backup key this engine does not hold (GET /system/backup-key) is refused before anything is made: '
            .'409 `backup_key_mismatch` on `source.name` or `source.backup`, with the `key_fingerprint` it needs. A template whose delete is queued is refused with 409 `template_busy` on `source.name`. The task of a `template` or `backup` create carries `details.domain`, the '
            .'new project\'s domain, allocated when none was sent, and when it fails `details.error_code` beside '
            .'`details.error`: `checksum_mismatch` (an item does not match the manifest\'s sha256), `template_changed` or '
            .'`backup_changed` (the manifest changed since the call), `template_not_found`, `stored_backup_not_found`, '
            .'`backup_items_missing`, `manifest_invalid`, `manifest_schema_unsupported`, `backup_key_mismatch` (with `details.key_fingerprint`, the key the manifest needs), `archive_unsafe` (an archive '
            .'holds what no account may get), `store_unreachable`, `container_not_found`, `database_exists`; a failure '
            .'of another kind has no code. `runtime` is `container` or `php_hosting`; a source implies '
            .'its own (git and archive: container, wordpress: php_hosting, project: the original\'s), omitted it is '
            .'container, and a contradicting one is refused. Limits, hosting settings, dedicated addresses and build '
            .'options sit in objects of their own. A key the body does not have is refused (`unknown_field`), and a '
            .'field of the flat body (`git_repo`, `template`, `memory_limit`, ...) with `legacy_field` and its '
            .'`replacement`; every refusal names the field as sent (`source.url`, `limits.memory`, `domain.name`), '
            .'with the same codes the flat body answers. Nothing is created when the body is refused, including a '
            .'repository the engine cannot read or an upload that is gone. The task carries `details.source_type`; '
            .'a copy is a CopyProject task (`details.action: copy`). **The flat body is still accepted** as before (a '
            .'body with a key only it has, such as `username`, `template`, `git_repo` or a `domain` string, and none '
            .'of runtime, source, limits, settings, network, build, site_password), until a later major version '
            .'removes it; a body of nothing but `name` and `email` is the typed one, an empty container project. GET '
            .'/system/info lists `project_source` in `features` where this body is understood. Unless the caller has a '
            .'domain of its own, leave `domain` out: the engine picks the best public name it can (a configured sites '
            .'base domain, else a free panelalpha.online label, else <name>.<cert_domain>; a copy of a project is named '
            .'clone.<source domain>), and project_get says which. X-Deploy-Stream is not supported here. A call that '
            .'sends no body at all is refused with 400 `body_required`; `{}` is the empty container project. '
            .self::INSPECTION_DOC,
        summary: 'Create a new hosting project (async)',
        x: ['mcp-description' => 'Creates a project and deploys it in the background: answers a task `id`; poll task_get until '
            .'completed, failed or cancelled. `source` says what to deploy: {"type": "git", "url": "https://github.com/owner/repo", '
            .'"branch": "main"} (private: "auth": {"type": "token", "token": "vault:<key>"}; SSH remote: "auth": {"type": '
            .'"deploy_key", "key": "vault:<key>"} from vault_deploy_key_create), {"type": "archive", "url": "https://..."} or '
            .'{"type": "archive", "upload_id": "..."} from upload_create, {"type": "project", "from": "<name>"} to copy a '
            .'project, {"type": "wordpress", "title": "...", "admin": {"user", "email", "password"}}, {"type": "template", '
            .'"container": "<store>", "name": "<template>"} to restore a template from a backup store (a WordPress one '
            .'also takes "wordpress": {"admin_user", "admin_email", "admin_password"}), {"type": "backup", "container": '
            .'"<store>", "project": "<name>", "backup": "<id>"} to restore a project\'s backup from a backup store, '
            .'whichever engine wrote it (stored_backup_list shows them), {"type": "image", "image": "n8nio/n8n:latest"} to '
            .'run a published image from any registry, nothing built ("port" when the image exposes none or several, '
            .'"volumes": {"data": "/path"} for what must outlive a redeploy, private: "auth": {"type": "token", "username": '
            .'"...", "token": "vault:<key>"}), or omit it for an empty container project. Leave `domain` out unless the user has a domain of their own: then {"name": "...", '
            .'"tunnel": "none"}. For a public github.com repository `data.inspection` says before the clone whether it may deploy. '
            .'When the user wants one answer with the finished project and can wait, project_create_sync deploys inside the call and returns the project.'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'name',
                    type: 'string',
                    example: 'shop',
                    nullable: true,
                    description: 'The project name: 3-15 lowercase letters and digits, starting with a letter. Generated when '
                        .'omitted, from the repository, the domain or the copied project, with a numeric suffix when taken.',
                ),
                new OA\Property(property: 'runtime', type: 'string', enum: ['container', 'php_hosting'], nullable: true,
                    description: 'container: the application runs in containers of its own. php_hosting: classic Apache/PHP-FPM '
                        .'hosting. Omitted: what the source implies, else container.'),
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'owner@example.com', nullable: true),
                new OA\Property(property: 'site_password', type: 'string', nullable: true, description: 'Protect the whole site with this password (1-255 characters).', x: ['mcp-hide' => true]),
                new OA\Property(property: 'domain', ref: '#/components/schemas/ProjectDomain'),
                new OA\Property(property: 'limits', ref: '#/components/schemas/ProjectLimits'),
                new OA\Property(property: 'settings', ref: '#/components/schemas/ProjectCreateSettings'),
                new OA\Property(property: 'network', ref: '#/components/schemas/ProjectNetwork'),
                new OA\Property(property: 'source', ref: '#/components/schemas/ProjectSource'),
                new OA\Property(property: 'build', ref: '#/components/schemas/ProjectBuild'),
            ],
        )),
        tags: ['Projects'],
        responses: [
            new OA\Response(response: 202, description: 'Account created; deploy queued. `data.inspection` as described above.', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: 'X-Deploy-Stream is not supported on the async path'),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'The PHP webserver is being switched (problems[].code webserver_switching); try again once it has ended', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function storeAsync(ProjectCreateRequest $request, ProjectCreation $creation): JsonResponse
    {
        $this->refuseDeployStreamOnQueuedCreate($request);

        return AcceptedTask::of($creation->queue($request->spec()));
    }

    #[OA\Post(
        path: '/users',
        description: 'Synchronous create: runs the deploy inside the request and returns the finished project, '
            .'for when the caller wants one answer with the result rather than a task to poll. Takes the flat '
            .'body POST /projects still accepts, so over the REST API a body of only a name is classic hosting '
            .'unless `template` is dind; the MCP tool sends dind when `template` is omitted. Supports X-Deploy-Stream: ndjson '
            .'for a container project (template dind or a git_repo); with classic hosting the header is refused with 400. '
            .'A call that sends no body at all is refused with 400 `body_required`. '
            .'Unless the caller has a domain of its own, the name to give a project is a free '
            .'label under panelalpha.online: the zone is a wildcard in front of the PanelAlpha Online '
            .'proxy, so any label resolves worldwide, with a trusted certificate, and no DNS to '
            .'configure. Pass it as `domain` here, then attach it with POST '
            .'/projects/{username}/domains/{domain}/tunnels using the same hostname and provider '
            .'panelalpha. The two must match: the proxy forwards with the Host of the domain the '
            .'tunnel is attached to, so a tunnel on any other local domain makes the application '
            .'answer under a name nobody typed. Labels are first come, first served and are not '
            .'released when a tunnel is deleted -- add a short random suffix, and on 422 pick '
            .'another. Where there is no license key or no public IPv4, fall back to '
            .'<name>.<cert_domain> from GET /system/info, which resolves to this host but is served '
            .'a self-signed certificate. '.self::INSPECTION_DOC,
        summary: 'Create a new hosting project (synchronous)',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            // Nothing is required: validation has never demanded an email, and
            // a create whose every detail is generated has nothing to demand.
            properties: [
                new OA\Property(
                    property: 'username',
                    type: 'string',
                    example: 'johndoe',
                    nullable: true,
                    description: 'The project account name. Generated when omitted: from the repository '
                        .'name, else the domain, else the recipe, else "app" -- with a random numeric '
                        .'suffix when that name is taken. 3-15 lowercase letters and digits, starting '
                        .'with a letter.',
                    x: ['mcp-description' => '3-15 lowercase letters and digits, starting with a letter. Generated from the repository or domain when omitted.']
                ),
                new OA\Property(
                    property: 'domain',
                    type: 'string',
                    example: 'shop-4f2a.panelalpha.online',
                    nullable: true,
                    description: 'The main domain. Omitted, the engine picks the best public name it can: '
                        .'<username>.<sites_base_domain>, a free panelalpha.online label, or <username>.<cert_domain>, '
                        .'in that order. Prefer a label under panelalpha.online and a matching tunnel -- see the '
                        .'description above.',
                    x: ['mcp-description' => 'Only for a domain of the user\'s own, with tunnel: none. Omitted, the engine picks the best public name it can.']
                ),
                new OA\Property(property: 'domain_redirect_url', type: 'string', nullable: true),
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'john@example.com'),
                new OA\Property(property: 'disk_space_limit', type: 'integer', example: 10240, description: 'MB, -1 for unlimited'),
                new OA\Property(property: 'memory_limit', type: 'integer', example: 2048, description: 'MB, at least 6, or 256 for a container project (template dind or a git_repo). Omitted: memory_budget.default_project_mb, the RAM of the server less what is kept for the engine. Refused when larger than memory_budget.max_project_mb in GET /metrics/current', x: ['mcp-description' => 'MB, at least 6, or 256 for a container project (template dind or a git_repo). Default: the server\'s RAM less the engine\'s share, which is also the most allowed.']),
                new OA\Property(property: 'cpu_limit', type: 'number', format: 'float', example: 1.0, nullable: true, description: 'CPU cores, -1 for unlimited'),
                new OA\Property(property: 'bandwidth_limit', type: 'integer', nullable: true, description: 'MB a month, -1 for unlimited. Reported against the month\'s transfer, never enforced'),
                new OA\Property(property: 'mysql_databases_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'pgsql_databases_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'ftp_accounts_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'sftp_accounts_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'addon_domains_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'subdomains_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'inodes_limit', type: 'integer', nullable: true, description: '-1 for unlimited'),
                new OA\Property(property: 'dedicated_ipv4', type: 'boolean', example: false),
                new OA\Property(property: 'dedicated_ipv6', type: 'boolean', example: false),
                new OA\Property(
                    property: 'template',
                    type: 'string',
                    nullable: true,
                    description: 'dind runs an application in containers of its own, and is what a git_repo '
                        .'deploys into. Omitted over the REST API, the project is classic shared hosting '
                        .'(default: Apache/PHP-FPM, for WordPress and plain PHP sites).',
                    x: ['mcp-default' => 'dind', 'mcp-description' => 'dind runs the app in containers of its own; the other templates are classic shared hosting.']
                ),
                new OA\Property(
                    property: 'tunnel',
                    type: 'string',
                    enum: ['panelalpha', 'none'],
                    nullable: true,
                    description: 'How the domain reaches this host. Omitted, the Engine setting '
                        .'`default_tunnel` decides: `none` keeps the name the domain already resolves on '
                        .'(`<name>.<cert_domain>` or the configured sites_base_domain) and registers '
                        .'nothing at PanelAlpha Online; `panelalpha` and an unset setting both give the '
                        .'default ladder, where a configured sites_base_domain comes first and otherwise '
                        .'a free label under panelalpha.online is allocated, made the project domain and '
                        .'attached in this one call, so `domain`, if given at all, must be that same '
                        .'name. GET /system/info reports the setting. A Cloudflare tunnel is not '
                        .'available here: it needs the project\'s API token, which can only be set once '
                        .'the project exists -- create it, PUT '
                        .'/projects/{username}/settings/cloudflare-api-token, then POST the tunnel.',
                    x: ['mcp-description' => 'Omitted, the Engine setting `default_tunnel` decides: none uses `<name>.<cert_domain>` and registers nothing; panelalpha and an unset setting both use the default ladder (a configured base domain first, a free panelalpha.online name otherwise). An explicit value here wins.']
                ),
                new OA\Property(
                    property: 'git_repo',
                    type: 'string',
                    nullable: true,
                    example: 'https://github.com/owner/repo.git',
                    description: 'HTTPS clone URL. An SSH remote (git@host:owner/repo.git, ssh://...) is '
                        .'refused here, because it clones only with the project\'s deploy key and a project '
                        .'has none until it exists: create the project without git_repo, POST '
                        .'/projects/{username}/git/deploy-key, add the returned public key to the repository, '
                        .'then POST /projects/{username}/git/connect. A schemeless github.com/owner/repo is '
                        .'accepted and has the scheme filled in.',
                    x: ['mcp-description' => 'HTTPS clone URL; github.com/owner/repo also works. For an SSH remote, create the project without it, then git_deploy_key_create and git_connect.']
                ),
                new OA\Property(property: 'git_branch', type: 'string', nullable: true),
                new OA\Property(
                    property: 'git_token',
                    type: 'string',
                    nullable: true,
                    description: 'Optional HTTPS token injected at clone time. Never logged or returned in GET /users. '
                        .'A `vault:<key>` from vault_secret_create is accepted here in place of the literal token, '
                        .'so the token itself never passes through the calling agent. A `project` entry becomes '
                        .'this project\'s own and is refused to any other; a `global` one may be used by any '
                        .'project. Omitted, the repository is cloned anonymously.',
                    x: ['mcp-description' => 'Token for a private repository. Prefer a `vault:<key>` from vault_secret_create over the token itself.']
                ),
                new OA\Property(
                    property: 'env_vars',
                    type: 'object',
                    nullable: true,
                    additionalProperties: new OA\AdditionalProperties(type: 'string'),
                    description: 'Optional KEY=value overrides. Stored on the project and applied to its '
                        .'.env and its container environment on every deploy, outranking what the platform '
                        .'generates. An empty value is not an override and is not stored.',
                    x: ['mcp-description' => 'KEY=value applied to the app\'s .env and container on every deploy.']
                ),
                new OA\Property(
                    property: 'recipe',
                    type: 'string',
                    nullable: true,
                    description: 'Deploy with this recipe instead of the one detection picks. Takes an id '
                        .'from `application.candidates` on POST /source/inspect, and inspecting with the '
                        .'same id previews exactly what this deploys. An id that neither this engine nor the '
                        .'project\'s own `.panelalpha` recipe has is refused with 422 `recipe_unknown` before '
                        .'anything is created or queued, never falling back to detection; a repository not read '
                        .'before its first deploy is held to this engine\'s recipes. The recipe is stored on the '
                        .'project: a later deploy that names none, such as a plain rebuild or a push, uses it '
                        .'again, and naming another replaces it.',
                    example: 'php',
                    x: ['mcp-description' => 'Recipe id to use instead of the detected one, from source_inspect\'s application.candidates. Stored: a later deploy without one uses it again.']
                ),
                new OA\Property(
                    property: 'workload',
                    type: 'string',
                    enum: ['web', 'worker'],
                    nullable: true,
                    description: 'What the project runs as. `worker` is a long-running process with no port, '
                        .'such as a queue consumer or a chat bot: it gets no domain, no route, no certificate '
                        .'and no HTTP health check, and its deploy succeeds once its process stays running for '
                        .'a settle window. Cannot be sent with `domain`. Left out, the repository\'s '
                        .'panelalpha.yaml decides, else web. A one-shot job is not a worker.',
                    x: ['mcp-description' => 'web or worker. worker: no domain, route or HTTP check; succeeds when its process stays up. Not with domain.']
                ),
                new OA\Property(
                    property: 'stages',
                    type: 'object',
                    nullable: true,
                    description: 'Commands this deploy runs, per stage (precheck, prepare, build, install, '
                        .'upgrade, start). A stage named here replaces that stage entirely; a stage left '
                        .'out keeps the platform defaults; a stage given as [] runs nothing. Each command '
                        .'is {id, run, optional, serve, timeout, workdir, role}. Applies to this deploy '
                        .'only - nothing is stored, so the next deploy without it is back on defaults.',
                    x: ['mcp-description' => 'Replace a stage\'s commands for this deploy only: {stage: [{id, run, ...}]} for precheck, prepare, build, install, upgrade, start; [] skips a stage.']
                ),
            ],
        )),
        tags: ['Projects'],
        responses: [
            new OA\Response(response: 201, description: 'Project created; the User resource plus `inspection`, as described above.', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 400, description: 'X-Deploy-Stream with an unsupported value, or for classic hosting'),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 409, description: 'The PHP webserver is being switched (problems[].code webserver_switching); try again once it has ended', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function store(UserStoreRequest $request, ProjectCreator $creator): JsonResponse|StreamedResponse
    {
        $streamDeploy = $this->wantsDeployStream($request);
        if ($streamDeploy && ! $request->createsContainer()) {
            abort(400, 'X-Deploy-Stream needs a container project (template dind or a git_repo): '
                .'classic hosting has no deploy to stream.');
        }

        $user = $creator->provisionForDeploy($request->newProjectInput($request->nameField()));
        $deployLogger = $creator->startDeployLog($user);

        if ($deployLogger !== null && $streamDeploy) {
            return $this->respondWithDeployStream(
                fn () => $creator->deploy($user, $deployLogger),
                $deployLogger,
                static fn () => ['username' => $user->username, 'domain' => $user->domain]
            );
        }

        $creator->deploy($user, $deployLogger);

        return self::withInspection((new UserResource($user))->response(), $creator->inspection());
    }

    /**
     * Refused before provisioning, so a stream-oriented client does not leave an account behind
     * with no matching HTTP response shape.
     */
    private function refuseDeployStreamOnQueuedCreate(Request $request): void
    {
        if ($request->headers->has('X-Deploy-Stream')) {
            abort(400, 'X-Deploy-Stream is not supported on POST /projects; use POST /users for a synchronous create.');
        }
    }

    /**
     * `data.inspection`: what the inspection before the clone found, or null
     * when it did not run. A create and a source attach carry it.
     */
    private static function withInspection(JsonResponse $response, ?CreateInspection $inspection): JsonResponse
    {
        $payload = $response->getData(true);
        if (is_array($payload) && is_array($payload['data'] ?? null)) {
            $payload['data']['inspection'] = FindingPresenter::inspection($inspection, $payload['data']['username'] ?? null);
            $response->setData($payload);
        }

        return $response;
    }

    /**
     * Opt-in NDJSON streaming of the deploy log, negotiated via the
     * X-Deploy-Stream request header. Unknown values are rejected, before
     * anything is created.
     */
    private function wantsDeployStream(Request $request): bool
    {
        $value = $request->headers->get('X-Deploy-Stream');
        if ($value === null || $value === '') {
            return false;
        }
        if ($value === 'ndjson') {
            return true;
        }
        abort(400, "Unsupported X-Deploy-Stream value: {$value}");
    }

    /**
     * Run the deploy pipeline inside a chunked NDJSON response. Every log
     * line and stage change is flushed immediately (tee in DeployLogger);
     * the final 'finish' frame carries the terminal status and, on success,
     * the user data the classic UserResource response would have returned.
     *
     * Client disconnects never abort the deploy itself (ignore_user_abort) —
     * the log files stay the source of truth and clients resume via the
     * deploy-log polling endpoint. The caller's HTTP response must not have
     * started yet (validation errors still go out as regular JSON).
     */
    private function respondWithDeployStream(\Closure $pipeline, ?DeployLogger $deployLogger, ?callable $userFrame = null): StreamedResponse
    {
        return self::ndjsonResponse(function () use ($pipeline, $deployLogger, $userFrame) {
            self::dropOutputBuffers();
            $this->runStreamedPipeline($pipeline, $deployLogger);
            self::emitFrame(self::closingFrame($deployLogger?->ownStatus(), $deployLogger?->getUsername(), $userFrame));
        }, ['X-Deploy-Stream-Accepted' => 'ndjson']);
    }

    /** @param array<string, mixed> $frame */
    private static function emitFrame(array $frame): void
    {
        echo json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        flush();
    }

    /**
     * Emits the start frame and runs the pipeline with its log teed into the stream. Lines written
     * before the stream opened (the "Deploy started" entry) ride along in the start frame, so the
     * consumer's offsets still line up with the log file.
     */
    private function runStreamedPipeline(\Closure $pipeline, ?DeployLogger $deployLogger): void
    {
        $backlog = $deployLogger !== null ? $deployLogger->read(0) : ['lines' => []];
        $latest = $deployLogger?->readLatest();

        DeployLogger::streamTo(self::emitFrame(...));
        try {
            self::emitFrame([
                'type' => 'start',
                'id' => $latest['id'] ?? null,
                'started_at' => $latest['started_at'] ?? null,
                'lines' => $backlog['lines'],
            ]);
            $pipeline();
        } catch (\Throwable $e) {
            self::closeLogAfterFailure($deployLogger, $e);
        } finally {
            DeployLogger::stopStreaming();
        }
    }

    /**
     * A ValidationException is expected once the pipeline has finished the log as failed or
     * cancelled; a log still running is closed as failed here, and anything else is logged.
     */
    private static function closeLogAfterFailure(?DeployLogger $deployLogger, \Throwable $e): void
    {
        $latest = $deployLogger?->readLatest();
        if (($latest['status'] ?? null) === DeployLogger::STATUS_RUNNING) {
            $deployLogger?->recordFailureOutput($e->getMessage());
            $deployLogger?->finish(
                DeployLogger::STATUS_FAILED,
                DeployFailureExplainer::explain($e->getMessage()) ?? $e->getMessage()
            );
        }
        if (! ($e instanceof ValidationException)) {
            Log::error("Streamed deploy failed: {$e->getMessage()}");
        }
    }

    /**
     * The last frame: `continue` while the log still runs or waits for its files (an archive account waits after
     * preparing, and a finish would make the wizard treat the placeholder as deployed), otherwise
     * `finish` with the terminal status and, on success, the user data.
     *
     * @param  array<string, mixed>|null  $latest
     * @return array<string, mixed>
     */
    private static function closingFrame(?array $latest, ?string $username, ?callable $userFrame): array
    {
        $status = $latest['status'] ?? null;
        if (in_array($status, [DeployLogger::STATUS_RUNNING, DeployLogger::STATUS_WAITING], true)) {
            return [
                'type' => 'continue',
                'status' => $status,
                'stage' => $latest['stage'] ?? null,
                'stages' => $latest['stages'] ?? [],
            ];
        }
        $frame = [
            'type' => 'finish',
            'status' => $status,
            'stage' => $latest['stage'] ?? null,
            'stages' => $latest['stages'] ?? [],
            'error' => DeployStatus::errorOf($latest ?? []),
            'warnings' => FindingPresenter::present(DeployStatus::warningsOf($latest ?? []), $username),
            'failure' => FindingPresenter::presentOne(DeployStatus::failureOf($latest ?? []), $username),
            'finished_at' => $latest['finished_at'] ?? null,
            'problem' => $latest['problem'] ?? null,
        ];
        if (
            $userFrame !== null
            && in_array($frame['status'], [DeployLogger::STATUS_SUCCESS, DeployLogger::STATUS_PARTIAL], true)
        ) {
            $frame['user'] = $userFrame();
        }

        return $frame;
    }

    #[OA\Post(
        path: '/projects/{username}/rebuild',
        summary: 'Redeploy a project',
        description: 'Detects, builds and starts the application again. A project deployed from git '
            .'is cloned again from the tip of its branch first: the deploy picks up new commits without a '
            .'pull, a revert to an older commit is undone, and files written into ~/project since the last '
            .'deploy are discarded. Keep such changes in the repository, and data the application writes in '
            .'its volumes or a database, which a rebuild keeps. Any other project is built from the files '
            .'already in ~/project, after importing `zip_path` into it when given (refused on a project '
            .'deployed from git). '.self::ARCHIVE_MODE_DESCRIPTION.' Without `recipe` it builds with the recipe '
            .'the project was created or last deployed with when one was named, and detects otherwise. The request is '
            .'checked and `env_vars` applied at once; the deploy itself runs in a queue job, and the answer '
            .'is 202 with a task (`details.action: rebuild`). Poll GET /tasks/{id} until it is completed, '
            .'failed or cancelled: a failure is on the task as `details.error`, and `details.problems` '
            .'carries its code, stage and deploy_log_offset. While a deploy of this project is queued or '
            .'running the answer is 409 with that deploy\'s `task_id`: follow it rather than calling again, '
            .'or cancel it with POST /tasks/{id}/cancel if it is stuck. `task_id` is null when the running '
            .'deploy was not started as a task (the CLI, a push); follow GET /projects/{username}/deploy-log '
            .'then. With X-Deploy-Stream: ndjson the deploy runs in the request instead and its log is '
            .'streamed as NDJSON.',
        x: ['mcp-description' => 'Detects, builds and starts the app again. A git project is cloned again '
            .'from its branch tip first, so files written into ~/project since the last deploy are lost: '
            .'commit them to the repository instead. Any other project builds from the files in ~/project, '
            .'importing `zip_path` first when given (refused on a git project); `mode` replace (default) removes '
            .'every file the archive does not carry, overwrite keeps them: ask the operator which. Without `recipe` '
            .'the recipe it was created or last deployed with is used again. Answers at once with a task `id`: '
            .'follow it with task_get until completed, failed or cancelled; a failure is in details.error '
            .'and details.problems. A 409 means a deploy is already running: follow the task_id it names '
            .'with task_get (task_cancel if it is stuck), or deploy_log_get when task_id is null, instead '
            .'of calling again.'],
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: 'env_vars',
                    type: 'object',
                    nullable: true,
                    additionalProperties: new OA\AdditionalProperties(type: 'string'),
                    description: 'KEY=value overrides, merged onto the ones the project already carries — '
                        .'send only what changes. An empty value removes that key; null clears them all.',
                    x: [
                        'mcp-description' => 'KEY=value changes merged onto the project\'s; an empty value removes a key, null clears them all.',
                        'mcp-nullable' => true,
                    ]
                ),
                new OA\Property(
                    property: 'zip_path', maxLength: 4096,
                    type: 'string',
                    nullable: true,
                    description: 'Optional archive under the project home to import into ~/project before detect/apply'
                ),
                new OA\Property(
                    property: 'mode',
                    type: 'string',
                    enum: ['replace', 'overwrite'],
                    default: 'replace',
                    nullable: true,
                    description: 'How the archive is written into ~/project. replace: ~/project becomes the archive, '
                        .'and every file it does not carry is removed. overwrite: the archive\'s files are written '
                        .'over those of the same name and nothing else is removed. Only with an archive.',
                    x: ['mcp-description' => 'replace (default): ~/project becomes the archive, files it does not carry are removed. overwrite: its files are written over the ones there, nothing is removed.']
                ),
                new OA\Property(
                    property: 'recipe', maxLength: 64,
                    type: 'string',
                    nullable: true,
                    description: 'Deploy with this recipe instead of the one detection picks. Takes an id '
                        .'from `application.candidates` on POST /source/inspect, and inspecting with the '
                        .'same id previews exactly what this deploys. An id that neither this engine nor the '
                        .'project\'s own `.panelalpha` recipe has is refused with 422 `recipe_unknown` before '
                        .'anything is created or queued, never falling back to detection; a repository not read '
                        .'before its first deploy is held to this engine\'s recipes. The recipe is stored on the '
                        .'project: a later deploy that names none, such as a plain rebuild or a push, uses it '
                        .'again, and naming another replaces it.',
                    example: 'php',
                    x: ['mcp-description' => 'Recipe id to use instead of the detected one, from source_inspect\'s application.candidates. Stored: a later deploy without one uses it again.']
                ),
                new OA\Property(
                    property: 'stages',
                    type: 'object',
                    nullable: true,
                    description: 'Commands this deploy runs, per stage. A stage named here replaces that '
                        .'stage entirely; a stage left out keeps the platform defaults; a stage given as '
                        .'[] runs nothing. Applies to this deploy only - nothing is stored.',
                    x: ['mcp-description' => 'Replace a stage\'s commands for this deploy only: {stage: [{id, run, ...}]} for precheck, prepare, build, install, upgrade, start; [] skips a stage.']
                ),
            ],
        )),
        responses: [
            new OA\Response(
                response: 200,
                description: 'With X-Deploy-Stream: ndjson: the deploy runs in the request and its log streams as '
                    .'NDJSON, a `start` frame, `line` and `stage` frames, then a `finish` frame with the status',
                content: new OA\MediaType(mediaType: 'application/x-ndjson'),
            ),
            new OA\Response(response: 202, description: 'Deploy queued; `data` is the task to follow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: 'Unsupported X-Deploy-Stream value'),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'A deploy of this project is already queued or running. '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'The project could not be locked to start the deploy, or, with X-Deploy-Stream: ndjson, its deploy log could not be opened to stream from'),
        ],
    )]
    public function rebuild(string $username, Request $request, ProjectRebuild $rebuild): JsonResponse|StreamedResponse
    {
        $user = $this->projectOr404($username);

        /** @var array{env_vars?: array<string, string>, zip_path?: string} $params */
        $params = $request->validate([
            // The same keys PUT /env-vars takes, refused with the same 422.
            'env_vars' => ['array', 'nullable', 'max:200', new EnvVarKeys, new EnvVarKeysNotReserved($user->getEnvVars()), new EnvVarValues],
            'env_vars.*' => 'string|nullable|max:8192',
            'zip_path' => 'string|nullable|max:4096',
            'stages' => 'array|nullable',
            'recipe' => 'string|nullable|max:64',
        ]);
        $zipPath = ($params['zip_path'] ?? '') !== '' ? $params['zip_path'] : null;
        $mode = ArchiveModeInput::parse($request->input(ArchiveModeInput::FIELD), $zipPath !== null);
        if ($zipPath !== null) {
            ProjectRebuild::refuseArchiveOnGitProject($user);
        }
        $plan = DeployPlanInput::parse($request->input(DeployPlanInput::FIELD));
        $recipe = RecipeChoiceInput::parse($request->input(RecipeChoiceInput::FIELD));
        self::refuseUnknownRecipe($user, $recipe);
        if ($zipPath !== null && $user->getTemplate() === 'dind') {
            $rebuild->assertArchive($user, $zipPath);
        }
        $stream = $user->getTemplate() === 'dind' && $this->wantsDeployStream($request);
        $envVars = array_key_exists('env_vars', $params)
            ? static fn (): array => ProjectRebuild::sentEnvVars($user, $request->input('env_vars'))
            : null;

        return $rebuild->whileIdle($user, fn () => $this->startRedeploy(
            $rebuild, $user, ProjectRebuild::REBUILD, $zipPath, $mode, $plan, $recipe, $stream, $envVars, $request->input('env_vars')
        ));
    }

    /**
     * Before the deploy is queued: one refused later leaves a working project marked failed while its old app serves.
     * The project's own recipe is read from the files it already has.
     *
     * @throws ProblemException
     */
    private static function refuseUnknownRecipe(User $user, ?string $recipe): void
    {
        RecipeChoiceInput::refuseUnknown($recipe, rtrim($user->getHomeDir(), '/').'/project', $user->getGitRepo());
    }

    /**
     * Queue the redeploy and answer 202 with its task; or, when the client
     * asked for the stream, run it here and stream its log. Runs while no
     * other deploy of the project can be queued or started. The env_vars are
     * resolved before anything starts, so a vault reference they cannot use is still a 422.
     *
     * @param  ?\Closure(): array<string, string>  $envVars  the env_vars to store, null to leave them
     * @param  mixed  $sentEnvVars  the env_vars as sent, before their vault references were read
     */
    private function startRedeploy(
        ProjectRebuild $rebuild,
        User $user,
        string $action,
        ?string $zipPath,
        ?ArchiveImportMode $mode,
        ?DeployPlan $plan,
        ?string $recipe,
        bool $stream,
        ?\Closure $envVars,
        mixed $sentEnvVars,
    ): JsonResponse|StreamedResponse {
        $env = $envVars !== null ? $envVars() : null;
        $deployLogger = $stream ? $this->openStreamLog($rebuild, $user, $action) : null;

        $rebuild->storeEnvVars($user, $env, $sentEnvVars);

        if ($deployLogger !== null) {
            app(DeployPlanContext::class)->set($plan);
            app(RecipeChoiceContext::class)->set($recipe);

            return $this->respondWithDeployStream(
                fn () => $rebuild->run($user, $action, $deployLogger, $zipPath, mode: $mode ?? ArchiveImportMode::Replace),
                $deployLogger,
                static fn () => ['username' => $user->username, 'domain' => $user->domain]
            );
        }

        $task = $rebuild->queue($user, $action, $zipPath, $plan, $recipe, mode: $mode);

        return TaskResource::make($task)->response()->setStatusCode(202);
    }

    /**
     * The log a streamed redeploy writes to. A deploy with no task that took the lock since the
     * idle check is answered as the check would have; a log that cannot be opened is a 503.
     */
    private function openStreamLog(ProjectRebuild $rebuild, User $user, string $action): DeployLogger
    {
        try {
            $deployLogger = $rebuild->openLogWithoutTask($user, $action);
        } catch (DeployAlreadyRunningException) {
            throw new DeployBusyException($user->username, null);
        }
        if ($deployLogger === null) {
            abort(new JsonResponse([
                'message' => 'The deploy log could not be opened, so there is nothing to stream. '
                    .'Try again, or leave out X-Deploy-Stream to queue the deploy.',
            ], 503));
        }

        return $deployLogger;
    }

    #[OA\Post(
        path: '/projects/{username}/deploy-archive',
        summary: 'Deploy an uploaded zip/tar into ~/project',
        description: 'Engine-only path: unwrap a single top-level directory, detect project type, apply strategy, '
            .'docker compose up. Upload the archive first: POST /projects/{username}/files/upload (file_upload '
            .'over MCP, with file_contents or file_url), or an FTP/SFTP account; zip_path is relative to the '
            .'account home, e.g. /project/app.zip. '.self::ARCHIVE_MODE_DESCRIPTION.' The archive is checked (it '
            .'exists in the home and is a .zip or .tar.gz) and `env_vars` applied at once; the deploy runs in a queue job, and the answer is '
            .'202 with a task (`details.action: deploy_archive`). Poll GET /tasks/{id} until it is completed, '
            .'failed or cancelled: a failure is on the task as `details.error`, and `details.problems` carries '
            .'its code, stage and deploy_log_offset. While a deploy of this project is queued or running the '
            .'answer is 409 with that deploy\'s `task_id`, as POST /projects/{username}/rebuild describes. '
            .'With X-Deploy-Stream: ndjson the deploy runs in the request instead and its log is streamed '
            .'as NDJSON.',
        x: ['mcp-description' => 'Deploys an archive already in the account (put there with file_upload or FTP), '
            .'e.g. zip_path /project/app.zip. A single top-level directory is unwrapped. `mode` replace (default) '
            .'makes ~/project the archive and removes every file it does not carry; overwrite writes the archive\'s '
            .'files over those of the same name and removes nothing. The deploy cannot be undone in either mode: '
            .'ask the operator which mode, and confirm first. '
            .'Answers at once with a task `id`: follow it with task_get until completed, failed or cancelled; a '
            .'failure is in details.error and details.problems. A 409 means a deploy is already running: follow '
            .'the task_id it names with task_get (task_cancel if it is stuck), or deploy_log_get when task_id is '
            .'null, instead of calling again.'],
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['zip_path'],
            properties: [
                new OA\Property(property: 'zip_path', maxLength: 4096, type: 'string', example: '/project/app.zip'),
                new OA\Property(
                    property: 'mode',
                    type: 'string',
                    enum: ['replace', 'overwrite'],
                    default: 'replace',
                    nullable: true,
                    description: 'How the archive is written into ~/project. replace: ~/project becomes the archive, '
                        .'and every file it does not carry is removed. overwrite: the archive\'s files are written '
                        .'over those of the same name and nothing else is removed. Only with an archive.',
                    x: ['mcp-description' => 'replace (default): ~/project becomes the archive, files it does not carry are removed. overwrite: its files are written over the ones there, nothing is removed.']
                ),
                new OA\Property(
                    property: 'env_vars',
                    type: 'object',
                    nullable: true,
                    additionalProperties: new OA\AdditionalProperties(type: 'string'),
                    description: 'KEY=value overrides, merged onto the ones the project already carries — '
                        .'send only what changes. An empty value removes that key; null clears them all.',
                    x: [
                        'mcp-description' => 'KEY=value changes merged onto the project\'s; an empty value removes a key, null clears them all.',
                        'mcp-nullable' => true,
                    ]
                ),
                new OA\Property(
                    property: 'recipe', maxLength: 64,
                    type: 'string',
                    nullable: true,
                    description: 'Deploy with this recipe instead of the one detection picks. Takes an id '
                        .'from `application.candidates` on POST /source/inspect, and inspecting with the '
                        .'same id previews exactly what this deploys. An id that neither this engine nor the '
                        .'project\'s own `.panelalpha` recipe has is refused with 422 `recipe_unknown` before '
                        .'anything is created or queued, never falling back to detection; a repository not read '
                        .'before its first deploy is held to this engine\'s recipes. The recipe is stored on the '
                        .'project: a later deploy that names none, such as a plain rebuild or a push, uses it '
                        .'again, and naming another replaces it.',
                    example: 'php',
                    x: ['mcp-description' => 'Recipe id to use instead of the detected one, from source_inspect\'s application.candidates. Stored: a later deploy without one uses it again.']
                ),
                new OA\Property(
                    property: 'stages',
                    type: 'object',
                    nullable: true,
                    description: 'Commands this deploy runs, per stage. A stage named here replaces that '
                        .'stage entirely; a stage left out keeps the platform defaults; a stage given as '
                        .'[] runs nothing. Applies to this deploy only - nothing is stored.',
                    x: ['mcp-description' => 'Replace a stage\'s commands for this deploy only: {stage: [{id, run, ...}]} for precheck, prepare, build, install, upgrade, start; [] skips a stage.']
                ),
            ],
        )),
        responses: [
            new OA\Response(
                response: 200,
                description: 'With X-Deploy-Stream: ndjson: the deploy runs in the request and its log streams as '
                    .'NDJSON, a `start` frame, `line` and `stage` frames, then a `finish` frame with the status',
                content: new OA\MediaType(mediaType: 'application/x-ndjson'),
            ),
            new OA\Response(response: 202, description: 'Deploy queued; `data` is the task to follow', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: 'Unsupported X-Deploy-Stream value'),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'A deploy of this project is already queued or running. '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'The project could not be locked to start the deploy, or, with X-Deploy-Stream: ndjson, its deploy log could not be opened to stream from'),
        ],
    )]
    public function deployArchive(string $username, Request $request, ProjectRebuild $rebuild): JsonResponse|StreamedResponse
    {
        $user = $this->projectOr404($username);
        ProjectRebuild::refuseArchiveOnClassicProject($user);

        /** @var array{zip_path: string, env_vars?: array<string, string>} $params */
        $params = $request->validate([
            'zip_path' => 'string|required|max:4096',
            // The same keys PUT /env-vars takes, refused with the same 422.
            'env_vars' => ['array', 'nullable', 'max:200', new EnvVarKeys, new EnvVarKeysNotReserved($user->getEnvVars()), new EnvVarValues],
            'env_vars.*' => 'string|nullable|max:8192',
            'stages' => 'array|nullable',
            'recipe' => 'string|nullable|max:64',
        ]);
        $mode = ArchiveModeInput::parse($request->input(ArchiveModeInput::FIELD), true);
        ProjectRebuild::refuseArchiveOnGitProject($user);
        $plan = DeployPlanInput::parse($request->input(DeployPlanInput::FIELD));
        $recipe = RecipeChoiceInput::parse($request->input(RecipeChoiceInput::FIELD));
        self::refuseUnknownRecipe($user, $recipe);
        $rebuild->assertArchive($user, $params['zip_path']);
        $stream = $this->wantsDeployStream($request);
        $envVars = array_key_exists('env_vars', $params)
            ? static fn (): array => ProjectRebuild::sentEnvVars($user, $request->input('env_vars'))
            : null;

        return $rebuild->whileIdle($user, fn () => $this->startRedeploy(
            $rebuild, $user, ProjectRebuild::DEPLOY_ARCHIVE, $params['zip_path'], $mode, $plan, $recipe, $stream, $envVars, $request->input('env_vars')
        ));
    }

    #[OA\Post(
        path: '/projects/{username}/source',
        summary: 'Attach a git source to a project that has none',
        description: 'Gives a project created before its source was known the repository it deploys from, and '
            .'deploys it. Only a dind project (`template: dind`) that carries no git_repo and has not produced '
            .'an application yet is accepted: the account a source-less create leaves waiting for files. A '
            .'classic shared-hosting project, and a dind project that already runs an application, are refused '
            .'with 409 problems[{field: git_repo, code: project_not_eligible}] -- converting a classic account '
            .'to dind is not supported, and an existing application is not replaced. A project that already has '
            .'a git_repo is refused with 409 problems[{field: git_repo, code: source_already_attached}]. The '
            .'repository is read as POST /projects reads it: vault references resolved, private, loopback and '
            .'reserved addresses refused, and the remote probed for the branch. The source is stored and the '
            .'deploy runs in a queue job; the answer is 202 with a task (`details.action: attach_source`, '
            .'`details.git_repo`). Follow it as a create. While a deploy of this project is queued or running '
            .'the answer is 409 with that deploy\'s `task_id`. A clone or build failure leaves the project dind '
            .'with the source attached and a failed deploy, which POST /projects/{username}/rebuild retries.',
        x: ['mcp-description' => 'Gives a dind project created without a source the git_repo it deploys from, and '
            .'deploys it. Answers at once with a task `id`: follow it with task_get until completed, failed or '
            .'cancelled; a failure is in details.error and details.problems. Refuses a project that already has a '
            .'git_repo, a classic project, and a dind project already running an application.'],
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['git_repo'],
            properties: [
                new OA\Property(
                    property: 'git_repo',
                    type: 'string',
                    example: 'https://github.com/owner/repo.git',
                    description: 'HTTPS clone URL, the same rule POST /projects applies. A schemeless '
                        .'github.com/owner/repo is accepted and has the scheme filled in.',
                ),
                new OA\Property(property: 'git_branch', type: 'string', nullable: true, description: 'Branch or tag to deploy; omitted, the remote default branch.'),
                new OA\Property(
                    property: 'git_token',
                    type: 'string',
                    nullable: true,
                    description: 'Optional HTTPS token injected at clone time. A `vault:<key>` from vault_secret_create '
                        .'is accepted here in place of the literal token. Never logged or returned.',
                ),
                new OA\Property(
                    property: 'env_vars',
                    type: 'object',
                    nullable: true,
                    additionalProperties: new OA\AdditionalProperties(type: 'string'),
                    description: 'Optional KEY=value overrides, merged onto the ones the project already carries. '
                        .'An empty value removes that key; null clears them all.',
                    x: ['mcp-nullable' => true],
                ),
                new OA\Property(
                    property: 'recipe',
                    type: 'string',
                    nullable: true,
                    description: 'Deploy with this recipe instead of the one detection picks. Stored on the project, so a later deploy that names none uses it again.',
                    example: 'php',
                ),
                new OA\Property(
                    property: 'stages',
                    type: 'object',
                    nullable: true,
                    description: 'Commands this deploy runs, per stage. This deploy only.',
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 202, description: 'Source stored; deploy queued. `data` is the task to follow, with `data.inspection` as a create returns it.', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'A deploy of this project is already queued or running (message and task_id), or the project cannot take a source (problems: source_already_attached, project_not_eligible). '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: 'The project could not be locked to start the attach'),
        ],
    )]
    public function attachSource(string $username, ProjectSourceAttachRequest $request, ProjectSourceSetter $setter): JsonResponse
    {
        return AcceptedTask::of($setter->attachGit($this->projectOr404($username), $request->newProjectInput('username')));
    }

    #[OA\Post(
        path: '/projects/{username}/clone',
        summary: 'Clone a project',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'new_username', type: 'string', nullable: true),
                new OA\Property(property: 'domain', type: 'string', nullable: true),
                new OA\Property(
                    property: 'copy_databases',
                    description: 'Copy the source project\'s MySQL databases under the clone prefix. Defaults to true. '
                        .'A classic WordPress site cannot be copied without them: false is refused with 422 '
                        .'`wordpress_copy_needs_databases` before anything is copied.',
                    type: 'boolean',
                    nullable: true,
                ),
            ],
        )),
        responses: [
            new OA\Response(response: 201, description: 'Cloned project', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OUT_OF_SCOPE_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * Clone a project.
     *
     * Creates a new project with the same resource limits and settings as the
     * source, and copies the source's home directory (including named Docker
     * volumes) and project config files to the new project after provisioning
     * completes. A clone given no domain is named `clone.` in front of its
     * source's, never the `staging.` address its source's staging copy takes.
     * A source on a free panelalpha.online name gets a clone with a new name of
     * its own there, since a name below it would not be served over HTTPS. An
     * anonymous volume (an image's own VOLUME the compose file does not name) is
     * not copied: the response's `warnings` names each one that held data.
     *
     * Subdomains, FTP/SFTP accounts and dedicated IP addresses are NOT copied.
     * MySQL databases are, under the clone's prefix, together with the users
     * that reach them, unless `copy_databases` is false.
     *
     * @param  string  $username  Source project's name.
     */
    public function clone(string $username, UserCloneRequest $request, ProjectCopier $copier): UserResource
    {
        $srcUser = $this->projectOr404($username);

        /** @var array{new_username?: ?string, domain?: ?string, copy_databases?: ?bool} */
        $params = $request->validated();

        [$copy, $warnings] = $copier->cloneNow($srcUser, $params['new_username'] ?? null, $params['domain'] ?? null, $params['copy_databases'] ?? true);
        $resource = new UserResource($copy);

        return $warnings === [] ? $resource : $resource->additional(['warnings' => $warnings]);
    }

    #[OA\Post(
        path: '/projects/verify-new-username',
        summary: 'Check whether a project name is free',
        description: 'Answers 200 for every well-formed name: `valid` is true when the name is free. When it is not, '
            .'`valid` is false and `reason` says why: `taken` (another project uses it) or `unavailable` '
            .'(reserved on this host). Only a missing name, or one that breaks the naming rules, is refused with 422.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['username'],
            properties: [new OA\Property(property: 'username', type: 'string', example: 'johndoe')],
        )),
        responses: [
            new OA\Response(response: 200, description: 'The name was checked', content: new OA\JsonContent(
                required: ['valid'],
                properties: [
                    new OA\Property(property: 'valid', type: 'boolean', example: false),
                    new OA\Property(property: 'reason', type: 'string', enum: ['taken', 'unavailable'], example: 'taken', description: 'Only when `valid` is false'),
                    new OA\Property(property: 'message', type: 'string', example: 'Project name already in use.', description: 'Only when `valid` is false'),
                ],
            )),
            new OA\Response(response: 422, description: 'The name is missing or breaks the naming rules', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @return JsonResponse
     */
    public function verifyNewUsername(UserVerifyNewUsernameRequest $request)
    {
        /** @var array{
         *   username: string,
         * }
         */
        $params = $request->validated();

        return new JsonResponse(ProjectNameCheck::answer($params['username']));
    }

    #[OA\Get(
        path: '/projects/{username}',
        summary: 'Get a project',
        x: ['mcp-description' => 'The project\'s record: status, domain, template, limits and settings. '
            .'For resource use - disk, bandwidth and the space its container logs take - call project_usage.'],
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Project details', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return UserResource
     */
    public function show($username)
    {
        $user = $this->projectOr404($username);
        $user->loadMissing(['liveUser', 'stagingUser']);

        return new UserResource($user);
    }

    #[OA\Put(
        path: '/projects/{username}',
        summary: 'Update a project',
        description: 'A token limited to some projects may change `domain` and `email` only. The resource '
            .'limits and the PHP-FPM, LSPHP and Redis settings are the operator\'s: sending any of them '
            .'with such a token is refused with 403, naming the fields.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'domain', type: 'string', nullable: true, description: 'Renames the main domain. A name given as `www.example.org` becomes `example.org` with `www.example.org` as an alias, as adding a domain makes it. '
                    .'Not to a name under panelalpha.online (add it as a tunnel instead). '
                    .'A PanelAlpha Online tunnel that is the old name itself is deleted with it; any other tunnel of the main domain has to be deleted first.'),
                new OA\Property(property: 'email', type: 'string', format: 'email', nullable: true),
                new OA\Property(property: 'disk_space_limit', type: 'integer', nullable: true, description: 'MB, -1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'memory_limit', type: 'integer', description: 'MB, at least 6, or 256 for a container project. Can be changed, not removed. Refused when larger than memory_budget.max_project_mb in GET /metrics/current'),
                new OA\Property(property: 'cpu_limit', type: 'number', format: 'float', nullable: true, description: 'CPU cores, -1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'device_read_bps', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'device_write_bps', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'bandwidth_limit', type: 'integer', nullable: true, description: 'MB a month, -1 for unlimited; null clears the limit. Reported against the month\'s transfer, never enforced', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'mysql_databases_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'pgsql_databases_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'ftp_accounts_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'sftp_accounts_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'addon_domains_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'subdomains_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'inodes_limit', type: 'integer', nullable: true, description: '-1 for unlimited; null clears the limit', x: ['mcp-nullable' => true]),
                new OA\Property(property: 'workload', type: 'string', enum: ['web', 'worker'], description: 'What the project runs as. `worker` is a long-running process with no port: it gives up its domain, '
                    .'its certificate and every rule to it, and is judged by its process staying up instead of HTTP. `web` serves HTTP on its domain, given back under '
                    .'the project\'s name. A deployed project that runs as the other one is redeployed, and `task` is that deploy. A worker keeps no domain besides '
                    .'its main one: remove the others first. One-shot jobs are not workers: schedule them with cron or run them as deploy stages.',
                    x: ['mcp-description' => 'web or worker. worker: no domain, no route, no HTTP check; judged by its process staying up. Redeploys a deployed project; task is that deploy.']),
            ],
        )),
        responses: [
            new OA\Response(response: 200, description: 'Updated project. A project takes a new memory or CPU limit at once on its account container; '
                .'`warnings` is present when its running container could not take the CPU limit, which then applies when '
                .'the container is next recreated. `task` is the redeploy a changed `workload` queued', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'A new `domain` while a backup or restore of the project is queued or running, or while it is being deleted; `limits_busy` when another change of its limits is still being applied (the limits are saved: send the same request again). '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error; on domain: domain_taken when the domain is already on this engine, domain_proxy_zone for a name under panelalpha.online, domain_has_tunnels while the main domain has tunnels other than its own PanelAlpha Online name, domain_rename_failed when the rename itself fails', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    /**
     * @param  string  $username
     * @return UserResource
     */
    public function update($username, UserUpdateRequest $request)
    {
        $user = $this->projectOr404($username);

        /** @var array{
         *   domain?: string,
         *   email?: string,
         *   disk_space_limit?: int,
         *   memory_limit?: int,
         *   cpu_limit?: float,
         *   device_read_bps?: int,
         *   device_write_bps?: int,
         *   bandwidth_limit?: int,
         *   mysql_databases_limit?: int,
         *   pgsql_databases_limit?: int,
         *   ftp_accounts_limit?: int,
         *   sftp_accounts_limit?: int,
         *   addon_domains_limit?: int,
         *   subdomains_limit?: int,
         *   inodes_limit?: int,
         *   php_fpm_pool_settings?: string,
         *   lsphp_settings?: string,
         *   redis_config?: string,
         *   workload?: string
         * }
         */
        $params = $request->validated();
        $lsphpBefore = $user->getLsPhpSettings();
        $quotaBefore = self::quotaLimits($user);

        if (array_key_exists('email', $params)) {
            $user->email = $params['email'];
        }
        $this->applyResourceLimits($user, $params);
        $this->applyServiceSettings($user, $params);

        if (array_key_exists('domain', $params) && strcasecmp(trim((string) $params['domain']), (string) $user->domain) !== 0) {
            // Not under a running backup or restore, and none starts while the main domain moves.
            app(ProjectRebuild::class)->whileNoBackup($user, static function () use ($user, $params): void {
                MainDomainRename::apply($user, (string) $params['domain']);
                $user->save();
            });
        }

        $user->save();
        app(LsphpSettingsChange::class)->apply($user, $lsphpBefore);
        $warnings = $this->applyLimitsNow($user, $params, $quotaBefore);
        $task = array_key_exists(WorkloadChange::FIELD, $params) ? app(WorkloadChange::class)->apply($user, (string) $params[WorkloadChange::FIELD]) : null;
        $resource = new UserResource($user);

        return $resource->additional(array_filter([
            'warnings' => $warnings === [] ? null : $warnings,
            'task' => $task === null ? null : new TaskResource($task),
        ]));
    }

    /**
     * Stored as the console stores them: -1 is "no limit", and an explicit null clears the limit.
     *
     * @param  array<string, mixed>  $params
     */
    private function applyResourceLimits(User $user, array $params): void
    {
        foreach (ResourceLimit::all() as $limit) {
            if (array_key_exists($limit->key, $params)) {
                $raw = $params[$limit->key];
                $user->setDetails([$limit->key => $raw === null ? null : $limit->normalize($raw)]);
            }
        }
    }

    /** @param array<string, mixed> $params */
    private function applyServiceSettings(User $user, array $params): void
    {
        foreach (['php_fpm_pool_settings', 'lsphp_settings', 'redis_config'] as $key) {
            if (array_key_exists($key, $params)) {
                $user->setDetails([$key => $params[$key]]);
            }
        }
    }

    /**
     * A new disk, inode, memory or CPU limit is applied at once, not at the next rebuild: a running project is never
     * re-provisioned, so a quota set only there would keep the limit it was created with.
     *
     * A quota setquota refuses for the limits themselves fails the request instead of being stored unenforced.
     *
     * @param  array<string, mixed>  $params
     * @param  array{disk_space_limit: int|null, inodes_limit: int|null}  $quotaBefore
     * @return list<string> why a limit is saved but not in force yet
     *
     * @throws ValidationException
     */
    private function applyLimitsNow(User $user, array $params, array $quotaBefore): array
    {
        $project = $user->project(app(System::class));
        $sentQuota = array_intersect(array_keys($params), self::QUOTA_LIMITS);
        $quotaApplied = $sentQuota === [] || self::quotaApplied($project);
        $refusal = $quotaApplied ? null : $project->quotaRefusal();
        $warnings = $this->applyRuntimeLimits($project, $params);

        if ($refusal !== null) {
            // setquota changed nothing, so the stored limits go back to the ones the account still runs with.
            $user->setDetails($quotaBefore);
            $user->save();
            $message = "The disk and inode limits were not changed: setquota refused them ({$refusal}), so the account "
                .'keeps its previous quota. The rest of the request was applied.';
            throw ValidationException::withMessages(array_fill_keys(array_values($sentQuota), $message));
        }
        if (! $quotaApplied) {
            array_unshift($warnings, 'The disk limit is saved, but this server does not enforce it: setting the disk quota failed, '
                .'and the engine log says why.');
        }

        return $warnings;
    }

    /** @return array{disk_space_limit: int|null, inodes_limit: int|null} */
    private static function quotaLimits(User $user): array
    {
        $details = $user->getDetails();
        $limit = static fn (string $key): ?int => isset($details[$key]) ? (int) $details[$key] : null;

        return ['disk_space_limit' => $limit('disk_space_limit'), 'inodes_limit' => $limit('inodes_limit')];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    private function applyRuntimeLimits(ProjectAggregate $project, array $params): array
    {
        $warnings = [];
        $runtime = $project->runtime();
        if (! $runtime instanceof Dind && ! $runtime instanceof PhpHosting) {
            return $warnings;
        }

        if (array_intersect(array_keys($params), ['memory_limit', 'cpu_limit']) !== []) {
            $warnings = StoredLimits::apply($project->model(), static function () use ($runtime, $params, $warnings): array {
                if (array_key_exists('memory_limit', $params)) {
                    $runtime->applyMemoryLimit();
                }
                if (array_key_exists('cpu_limit', $params)) {
                    try {
                        $runtime->applyCpuLimit();
                    } catch (CpuLimitDeferred $deferred) {
                        $warnings[] = $deferred->getMessage();
                    }
                }

                return $warnings;
            });
        }

        return [...$warnings, ...self::appliedAtTheNextRebuild($runtime, $params)];
    }

    /**
     * Docker changes no device read or write limit on a running container, and the php-fpm pool is written when the
     * account is provisioned, so both apply at the next rebuild. The console command says the same.
     *
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    private static function appliedAtTheNextRebuild(Runtime $runtime, array $params): array
    {
        $warnings = [];
        if (array_key_exists('device_read_bps', $params) || array_key_exists('device_write_bps', $params)) {
            $warnings[] = 'The disk read and write limits are saved, but the running account keeps its current ones '
                .'until its container is next recreated: rebuild the project to apply them.';
        }
        if ($runtime instanceof PhpHosting && array_key_exists('php_fpm_pool_settings', $params)) {
            $warnings[] = 'The php-fpm pool settings are saved, but php-fpm keeps its current pool until the project is '
                .'next rebuilt: rebuild the project to apply them.';
        }
        if ($runtime instanceof PhpHosting && array_key_exists('redis_config', $params)) {
            $warnings[] = 'The Redis settings are saved, but Redis keeps its current ones until the project is next '
                .'rebuilt: rebuild the project to apply them.';
        }

        return $warnings;
    }

    /** The limit is already saved: a quota that could not be set is a warning, not an error page. */
    private static function quotaApplied(ProjectAggregate $project): bool
    {
        return StoredLimits::apply($project->model(), static function () use ($project): bool {
            try {
                return $project->configureQuota();
            } catch (\Throwable $e) {
                Log::warning("Disk limit for project {$project->username()} is NOT enforced: {$e->getMessage()}");

                return false;
            }
        });
    }

    #[OA\Put(
        path: '/projects/{username}/suspend',
        summary: 'Suspend a project',
        description: 'Its sites show the suspended page and its FTP and SFTP logins are refused, open sessions included. A container project\'s app is stopped, its containers and volumes kept; while the project is busy (a deploy, backup or restore queued or running) the suspend is refused with 409 and changes nothing, so it is sent again once the task ends. Only an unscoped token may call this: a token limited to some projects is refused with 403, even on its own project.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Project suspended', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: ApiDefinitions::PROTECTED_RESPONSE.'; or, for a container project, '.ApiDefinitions::BUSY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 503, description: 'The FTP or SFTP service could not be reached; the project is saved in its new state and the same request finishes it', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function suspend(string $username): UserResource
    {
        $user = $this->projectOr404($username);
        $system = app(System::class);
        $this->assertAppCanFollow($system, $user, true);

        $user->status = 'suspended';
        $user->save();

        $this->rotatePhpMyAdminSsoPassword($system, $user);
        $this->applyFileLoginSuspension($system, $user);
        $this->applyCronSuspension($system, $user);
        $this->applyMysqlSuspension($system, $user);
        $reloaded = $system->rebuildProjectDomains($user);
        $this->applyAppSuspension($system, $user);
        $this->applyFileLogins($system, $user, 'The project is suspended');

        return (new UserResource($user))->additional(['reload_pending' => ! $reloaded, 'file_logins' => FileLogins::state($user)]);
    }

    /**
     * The FTP and SFTP logins follow the project's state. A service that could not be reached is a 503 the caller
     * repeats: the state is saved already, and applying it again is safe.
     */
    private function applyFileLogins(System $system, User $user, string $done): void
    {
        try {
            $system->project($user)->fileLogins()->apply();
        } catch (\Throwable $e) {
            Log::error("FTP/SFTP logins of {$user->username} could not follow the project: ".$e->getMessage());
            abort(new JsonResponse([
                'message' => "{$done}, but its FTP and SFTP logins could not be changed to match: "
                    .$e->getMessage().' Send the same request again.',
                'file_logins' => FileLogins::state($user),
            ], 503));
        }
    }

    /**
     * An open phpMyAdmin session works through any domain's /phpmyadmin, so a new SSO password cuts
     * it off; the next token sets a fresh one. Best-effort: a failure is only logged.
     */
    private function rotatePhpMyAdminSsoPassword(System $system, User $user): void
    {
        try {
            $sso = SsoAccount::nameFor($user);
            if ($system->mysql()->users()->userExists($sso)) {
                $system->mysql()->users()->changeUserPassword($sso, Str::random(27));
            }
        } catch (\Throwable $e) {
            Log::warning("Could not rotate the phpMyAdmin SSO password of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * FTP and SFTP sign in past the web server, so a suspended project still read and wrote its files over them. Its
     * FTP logins are turned off and its SFTP logins left out of the sftp service, with their open sessions ended; on
     * unsuspend they come back. Best-effort, as the SSO rotation: a host without the ftp or sftp profile still
     * suspends, and a failure is only logged.
     */
    private function applyFileLoginSuspension(System $system, User $user): void
    {
        try {
            $user->project($system)->ftp()->applySuspension();
        } catch (\Throwable $e) {
            Log::warning("Could not apply the suspension to the FTP logins of {$user->username}: ".$e->getMessage());
        }
        try {
            $system->sftp()->rebuildSftpAccounts();
            if ($user->isSuspended()) {
                $system->sftp()->endSessions($user->sftpAccounts()->pluck('username')->all());
            }
        } catch (\Throwable $e) {
            Log::warning("Could not apply the suspension to the SFTP logins of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * cron runs the account's jobs past the web server too, so a suspended project kept running every one of them. Its
     * crontab keeps them as comments while it is suspended ({@see Cron}), and unsuspend writes them
     * back. Best-effort, as the file logins: a failure is only logged.
     */
    private function applyCronSuspension(System $system, User $user): void
    {
        try {
            $project = $user->project($system);
            $project->cron()->rewrite();
            if ($project->cron()->contents() !== '') {
                $project->reloadCron();
            }
        } catch (\Throwable $e) {
            Log::warning("Could not apply the suspension to the cron jobs of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * A container project's app kept running behind the suspended page: its scheduled jobs ran and it held its CPU and
     * memory. Its containers are stopped, kept with their volumes, and started on unsuspend, unless a stop asked for
     * before keeps them down. A busy project is refused up front ({@see assertAppCanFollow()}); a failure after that is
     * only logged, as the cron jobs: the front already refuses the site.
     */
    private function applyAppSuspension(System $system, User $user): void
    {
        $runtime = $this->appRuntime($system, $user, $user->isSuspended());
        if ($runtime === null) {
            return;
        }
        $action = $user->isSuspended() ? 'stop' : 'start';
        try {
            $result = app(ProjectRebuild::class)->whileIdle($user, static fn (): array => $runtime->projectAction($action));
            if ($result['exit_code'] !== 0) {
                Log::warning("Could not {$action} the app of {$user->username} for its suspension: ".trim($result['stderr']));
            }
        } catch (\Throwable $e) {
            Log::warning("Could not {$action} the app of {$user->username} for its suspension: ".$e->getMessage());
        }
    }

    /** The container runtime whose app a suspend stops or an unsuspend starts, or null when there is none to switch. */
    private function appRuntime(System $system, User $user, bool $suspend): ?Dind
    {
        $runtime = $system->project($user)->runtime();

        return $runtime instanceof Dind && ($suspend || ! $user->isAppStoppedByRequest()) ? $runtime : null;
    }

    /**
     * A queued deploy starts the app again and a backup holds it up, so a busy project is refused with its 409 before
     * its state changes: a 200 would claim an app switch that never happened.
     */
    private function assertAppCanFollow(System $system, User $user, bool $suspend): void
    {
        if ($this->appRuntime($system, $user, $suspend) !== null) {
            app(ProjectRebuild::class)->assertIdle($user);
        }
    }

    /**
     * The project's MySQL users sign in to the database server directly, so a suspended project still read and wrote
     * its databases with them. They are locked, their open sessions ended, and unlocked on unsuspend. Best-effort, as
     * the cron jobs: a failure is only logged.
     */
    private function applyMysqlSuspension(System $system, User $user): void
    {
        try {
            (new MysqlLogins($user, $system->mysql()))->apply();
        } catch (\Throwable $e) {
            Log::error("Could not apply the suspension to the MySQL users of {$user->username}: ".$e->getMessage());
        }
    }

    #[OA\Put(
        path: '/projects/{username}/unsuspend',
        summary: 'Unsuspend a project',
        description: 'Its sites and its FTP and SFTP logins come back, unless its file logins are turned off (`file-logins/disable`). A container project\'s app starts again, unless it was stopped on request before; while the project is busy the unsuspend is refused with 409 and changes nothing. Only an unscoped token may call this: a token limited to some projects is refused with 403, even on its own project.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Project unsuspended', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'For a container project, '.ApiDefinitions::BUSY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 503, description: 'The FTP or SFTP service could not be reached; the project is saved in its new state and the same request finishes it', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function unsuspend(string $username): UserResource
    {
        $user = $this->projectOr404($username);
        $system = app(System::class);
        $this->assertAppCanFollow($system, $user, false);

        $user->status = 'active';
        $user->save();

        $this->applyFileLoginSuspension($system, $user);
        $this->applyCronSuspension($system, $user);
        $this->applyMysqlSuspension($system, $user);
        $this->applyAppSuspension($system, $user);
        $reloaded = $system->rebuildProjectDomains($user);
        $this->applyFileLogins($system, $user, 'The project is unsuspended');

        return (new UserResource($user))->additional(['reload_pending' => ! $reloaded, 'file_logins' => FileLogins::state($user)]);
    }

    #[OA\Put(
        path: '/projects/{username}/file-logins/disable',
        summary: 'Turn off the FTP and SFTP logins of a project',
        description: 'Every FTP and SFTP account of the project is refused at login and its open sessions end; the sites keep running. The accounts, passwords and keys are kept, so `file-logins/enable` lets the same logins in again. A suspended project has its file logins off as well, whatever this says, until it is unsuspended. Repeating it changes nothing. Only an unscoped token may call this: a token limited to some projects is refused with 403, even on its own project.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'File logins off; `file_logins` beside `data` says `off`', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'The FTP or SFTP service could not be reached; the switch is saved and the same request finishes it', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function disableFileLogins(string $username): UserResource
    {
        return $this->switchFileLogins($username, false);
    }

    #[OA\Put(
        path: '/projects/{username}/file-logins/enable',
        summary: 'Turn the FTP and SFTP logins of a project back on',
        description: 'The FTP and SFTP accounts of the project log in again with the passwords and keys they had. While the project is suspended they stay refused, and come back when it is unsuspended. Repeating it changes nothing. Only an unscoped token may call this: a token limited to some projects is refused with 403, even on its own project.',
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'File logins on; `file_logins` beside `data` says `on`, or `off` while the project is suspended', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 503, description: 'The FTP or SFTP service could not be reached; the switch is saved and the same request finishes it', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function enableFileLogins(string $username): UserResource
    {
        return $this->switchFileLogins($username, true);
    }

    private function switchFileLogins(string $username, bool $on): UserResource
    {
        $user = $this->projectOr404($username);
        $system = app(System::class);
        $system->project($user)->fileLogins()->turn($on);
        $this->applyFileLogins($system, $user, 'The switch is saved');

        return (new UserResource($user))->additional(['file_logins' => FileLogins::state($user)]);
    }

    #[OA\Delete(
        path: '/projects/{username}',
        summary: 'Delete a project and everything in it',
        description: 'Deletes the project with its backups. With `keep_backups` its completed backups are kept '
            .'instead, without a project: their files stay in their stores, `kept_backup_ids` in the answer lists '
            .'them, and `GET /backups/kept` finds them under the project\'s name. A project created later under the '
            .'same name does not get them. They are deleted after the engine\'s retention '
            .'(`deleted_project_backup_days` in `GET /system/backup-settings`, 30 days by default), or with '
            .'`DELETE /backups/kept/{id}`. A backup that is not completed is deleted either way. Only an unscoped '
            .'token may send `keep_backups`: a project-scoped one is refused with 403 for it.',
        x: ['mcp-description' => 'Deletes the project and everything in it: its container, home files, MySQL '
            .'databases and users, domains, FTP/SFTP accounts, cron jobs and, unless keep_backups is set, its '
            .'backups. This cannot be undone. Ask the operator to confirm first and say what will be lost; a '
            .'backup is the only way back.'],
        security: [['bearerAuth' => []]],
        tags: ['Projects'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(
                name: 'keep_backups',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
                description: 'Keep the project\'s completed backups after it is deleted (default false). Accepted in a JSON body too.',
                x: ['mcp-description' => 'Set to keep the project\'s completed backups after the delete; kept_backup_list finds them by the project\'s name afterwards.'],
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Project deleted; `kept_backup_ids` lists the backups kept, empty without `keep_backups`', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', ref: '#/components/schemas/User'),
                    new OA\Property(property: 'kept_backup_ids', type: 'array', items: new OA\Items(type: 'integer')),
                ],
            )),
            new OA\Response(response: 403, description: ApiDefinitions::OPERATOR_ONLY_RESPONSE.' send `keep_backups`', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The delete is refused: a task, deploy, push or main domain rename is working on the project, its staging copy still exists, or a backup it would delete is in a read-only backup container (`backup_container_read_only`; nothing is torn down), or its backup container could not delete it (`backup_delete_failed`, naming the container and its error; the project stays). '.ApiDefinitions::PROTECTED_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error, or a field the delete does not take (`unknown_field`): nothing is deleted', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function destroy(string $username, ProjectDeleteRequest $request): JsonResponse
    {
        $user = $this->projectOr404($username);
        $kept = $this->deleteProject($user, $request->keepBackups());

        return (new UserResource($user))
            ->additional(['kept_backup_ids' => $kept])
            ->response();
    }

    protected function projectDeleter(): ProjectDeleter
    {
        return new ProjectDeleter;
    }

    /**
     * A refused delete is a refusal, not a failure: answered as it stands and not logged. Any other failure is logged and rethrown.
     *
     * @return list<int> the ids of the backups kept
     */
    private function deleteProject(User $user, bool $keepBackups): array
    {
        try {
            return $this->projectDeleter()->delete($user, $keepBackups);
        } catch (ProjectBusyException|ProblemException|BackupContainerReadOnlyException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::warning(
                "Could not delete user '{$user->username}': ".$e->getMessage(),
                ['exception' => $e],
            );
            throw $e;
        }
    }
}
