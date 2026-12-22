<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureProjectNotSuspended;
use App\Http\Requests\Git\GitChangeBranchRequest;
use App\Http\Requests\Git\GitCommitsRequest;
use App\Http\Requests\Git\GitConnectRequest;
use App\Http\Requests\Git\GitDeployKeyRequest;
use App\Http\Requests\Git\GitPathRequest;
use App\Http\Requests\Git\GitPullRequest;
use App\Http\Requests\Git\GitRevertRequest;
use App\Http\Requests\Git\GitStatusRequest;
use App\Http\Requests\Git\GitUpdateCredentialsRequest;
use App\Http\Resources\TaskResource;
use App\Http\Responses\Refusal;
use App\Lib\Git\DeployKey;
use App\Lib\Git\GitActions;
use App\Lib\Project\ProjectRebuild;
use App\Models\User;
use App\OpenApi\ApiDefinitions;
use App\System\Project\Git\Exception as GitException;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class GitController extends Controller
{
    private const QUEUED_ON_DEPLOY = 'On a Deploy-managed checkout (`managed_by` is `deploy`) the request is checked at once '
        .'(the remote is read, 400 with git\'s error when it cannot be; the branch or ref must exist, 422 otherwise), then the change and the rebuild after it '
        .'run in a queue job: the answer is 202 with a task. When git cannot run in the project\'s container (it is stopped, '
        .'or refuses the exec), the check is left to the job, which starts or repairs the container before the change; a start '
        .'that fails fails the task with its own error. Poll GET /tasks/{id} until it is completed, failed or '
        .'cancelled: a failure is on the task as `details.error` and `details.problems`, and `details.commit` is the '
        .'commit a completed one deployed. A new version that fails while the previous one still runs leaves it '
        .'serving, with its checkout put back';

    private const BUSY = 'While a deploy of a Deploy-managed checkout\'s project is queued or running the answer is 409 with '
        .'that deploy\'s `task_id`: follow it rather than calling again, or cancel it with POST /tasks/{id}/cancel if '
        .'it is stuck; `task_id` is null when the running deploy was not started as a task (the CLI, a push), and '
        .'GET /projects/{username}/deploy-log follows it then.';

    private const QUEUED_RESPONSE = 'Deploy-managed checkout: the change and the rebuild are queued; `data` is the task to follow';

    private const BUSY_RESPONSE = 'A deploy of this project is already queued or running. '.ApiDefinitions::PROTECTED_RESPONSE;

    private const GIT_ERROR_RESPONSE = 'Git failed, e.g. the remote could not be read';

    private const LOCK_RESPONSE = 'Deploy-managed checkout: the project could not be locked to queue the change; try again';

    private const COULD_NOT_RUN_RESPONSE = 'Git could not run: the project\'s container is not running, or docker refused the exec; the message carries docker\'s error';

    private const CHANGE_UNAVAILABLE_RESPONSE = self::LOCK_RESPONSE.'. '.self::COULD_NOT_RUN_RESPONSE;

    private const STATUS = 'Call this first. Optional `path` defaults to `project` on DinD and the document root '
        .'of the main domain on FPM/LiteSpeed. Query `fetch` updates remote-tracking refs before reporting. The '
        .'payload includes `managed_by`: `deploy` (account provisioned with git_repo; a pull, branch change '
        .'or revert rebuilds the app after it, as a task, and `project_rebuild` redeploys it unchanged) or '
        .'`site_git` (the Git tools change the checkout and nothing is rebuilt). `connecting: true` '
        .'means a connect is still fetching the repository: wait and poll; do not call connect again.';

    private const MCP_STOPPED_STATUS = 'A stopped project container answers 503 "Git could not run: the project\'s container is '
        .'not running (...)". On a managed_by deploy checkout git_pull, git_revert and git_change_branch start it themselves, '
        .'so do not tell the user to start the project first.';

    private const MCP_QUEUED = 'On a managed_by deploy checkout the change and the rebuild after it run in the background: '
        .'the answer is a task `id` at once (202); follow it with task_get until completed, failed or cancelled (a failure '
        .'is in details.error and details.problems, the deployed commit in details.commit). A stopped container does not '
        .'refuse the change: the task starts the container before it, so do not start the project first, and a start that '
        .'fails fails the task with its own error. A 409 means a deploy is already running: follow the task_id it names '
        .'with task_get (task_cancel if it is stuck), or deploy_log_get when task_id is null, instead of calling again.';

    #[OA\Get(
        path: '/projects/{username}/git/status',
        description: self::STATUS,
        summary: 'Git repository status',
        security: [['bearerAuth' => []]],
        tags: ['Git'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'fetch', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Git status', content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'data', type: 'object', properties: [
                        new OA\Property(property: 'path', type: 'string'),
                        new OA\Property(property: 'path_key', type: 'string'),
                        new OA\Property(property: 'managed_by', type: 'string', enum: ['deploy', 'site_git']),
                        new OA\Property(property: 'connected', type: 'boolean'),
                        new OA\Property(property: 'connecting', type: 'boolean'),
                        new OA\Property(property: 'connecting_since', type: 'string', format: 'date-time', nullable: true),
                        new OA\Property(property: 'repository_exists', type: 'boolean'),
                    ]),
                ],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The project is suspended and `fetch` was asked for: a suspended project\'s checkout is not fetched (`project_suspended`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: self::COULD_NOT_RUN_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
        x: ['mcp-description' => self::STATUS.' '.self::MCP_STOPPED_STATUS],
    )]
    public function status(string $username, GitStatusRequest $request, GitActions $git): JsonResponse
    {
        $params = $request->validated();
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->status($user, $params, $request->boolean('fetch')));
    }

    #[OA\Get(
        path: '/projects/{username}/git/branches',
        description: 'List git branches. Optional `path` defaults to `project` on DinD and the document root '
            .'of the main domain on FPM/LiteSpeed.',
        summary: 'List git branches',
        security: [['bearerAuth' => []]],
        tags: ['Git'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Branch list', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function branches(string $username, GitPathRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->branches($user, $request->validated()));
    }

    #[OA\Get(
        path: '/projects/{username}/git/commits',
        description: 'List git commits. Optional `path` defaults to `project` on DinD and the document root '
            .'of the main domain on FPM/LiteSpeed. Query `branch` filters the log; `limit` caps how many commits are returned. '
            .'A branch the checkout has not fetched is fetched once for the listing, so every branch another call lists can be listed here '
            .'before it is deployed; a branch the remote does not have is refused 422 with `problems[{field: git, code: git_branch_not_found}]`, '
            .'and one that could not be fetched 422 `git_branch_not_fetched`. Neither answer carries git\'s own error. '
            .'A deploy clones at depth 1, so a listing that reaches the end of that shallow history first fetches the '
            .'commits before it, up to `limit`; when the remote cannot be reached it lists what the checkout has.',
        summary: 'List git commits',
        security: [['bearerAuth' => []]],
        tags: ['Git'],
        parameters: [
            new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'branch', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: GitActions::MAX_COMMITS)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Commit list', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object'))],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: 'The project is suspended and the branch is not in its checkout: a suspended project\'s checkout is not fetched, and its listing never deepens the history (`project_suspended`)', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function commits(string $username, GitCommitsRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->commits($user, $request->validated()));
    }

    #[OA\Post(
        path: '/projects/{username}/git/connect',
        description: 'Connect a directory to a git remote. Optional `path` defaults to `project` on DinD '
            .'and the document root of the main domain on FPM/LiteSpeed. Body `repo_url` and `branch` are required. Optional '
            .'`token` is a PAT (never logged). Set `repair` to re-adopt a missing .git. On a `deploy` '
            .'account without repair this only keeps origin in sync and persists metadata — it does '
            .'not clone from scratch. An SSH `repo_url` (`git@host:owner/repo.git`) needs the project\'s '
            .'deploy key (POST /projects/{username}/git/deploy-key) added to the repository first. A `repo_url` '
            .'whose host resolves to an internal address, or does not resolve at all, is refused 422 with '
            .'`problems[{field: repo_url, code: host_refused}]`; anything that is not a URL (`file://`, `ext::`), and a URL with a user '
            .'or password in it, fails validation first: send the credential as `token`, which is never written to .git/config. The remote is read '
            .'before anything changes: a repository these credentials cannot read, and a branch it does not have, are refused 422 '
            .'with `problems[].code` `git_repository_not_found`, `git_token_refused`, `git_repository_unreachable` or '
            .'`git_branch_not_found`, and so is a host only a private address answers for with a traditional PHP project '
            .'(`git_remote_private`: its git runs in its own container, which reaches no private network whatever the operator '
            .'allows the engine); the checkout and the stored connection stay as they were. When the remote was read but '
            .'the first fetch into a new checkout then fails, as for an empty repository, the directory is still connected '
            .'(a first push can fill it) and the answer carries `sync_error`: why, and that the work tree has none of the '
            .'repository\'s files until a pull.',
        summary: 'Connect a directory to a git remote',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['repo_url', 'branch'],
            properties: [
                new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string'),
                new OA\Property(property: 'repo_url', description: 'HTTPS URL, or an SSH remote when the project has a deploy key.', type: 'string'),
                new OA\Property(property: 'branch', type: 'string'),
                new OA\Property(property: 'token', description: 'Access token, or the `vault:<key>` of a `git_token` vault entry.', type: 'string', nullable: true),
                new OA\Property(property: 'auth_type', type: 'string', enum: ['pat']),
                new OA\Property(property: 'repair', type: 'boolean'),
            ],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Connected', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'path', type: 'string'),
                    new OA\Property(property: 'managed_by', type: 'string', enum: ['deploy', 'site_git']),
                    new OA\Property(property: 'connected', type: 'boolean'),
                    new OA\Property(property: 'remote_url', type: 'string', nullable: true),
                    new OA\Property(property: 'branch', type: 'string', nullable: true),
                    new OA\Property(property: 'dirty', type: 'boolean'),
                    new OA\Property(property: 'tracking', type: 'string', nullable: true),
                    new OA\Property(property: 'commits_ahead', type: 'integer', nullable: true),
                    new OA\Property(property: 'commits_behind', type: 'integer', nullable: true),
                    new OA\Property(property: 'sync_error', description: 'Present only when the first fetch into a new checkout failed: the work tree is still empty.', type: 'string'),
                ])],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function connect(string $username, GitConnectRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->connectRemote($user, $request->validated()));
    }

    #[OA\Post(
        path: '/projects/{username}/git/disconnect',
        description: 'Disconnect git from a directory. Optional `path` defaults to `project` on DinD and '
            .'the document root of the main domain on FPM/LiteSpeed. Removes `origin` and site-git metadata; does not delete '
            .'working-tree files. Also removes the checkout\'s Deploy Hook, if it has one -- a '
            .'disconnected checkout has nothing for a push to deploy. Returns 422 when managed_by is `deploy`.',
        summary: 'Disconnect git from a directory',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string')],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Disconnected', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function disconnect(string $username, GitPathRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->disconnect($user, $request->validated()));
    }

    #[OA\Put(
        path: '/projects/{username}/git/change-branch',
        description: 'Change the tracked git branch. Optional `path` defaults to `project` on DinD and '
            .'the document root of the main domain on FPM/LiteSpeed. Body `branch` is required. Returns 422 if the working '
            .'tree is dirty or the remote branch does not exist. On a `site_git` checkout the change runs in the request '
            .'and the answer is 200 with the checkout. '.self::QUEUED_ON_DEPLOY.' (`details.action: change_branch`). '
            .self::BUSY,
        summary: 'Change the tracked git branch',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['branch'],
            properties: [
                new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string'),
                new OA\Property(property: 'branch', type: 'string'),
            ],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Branch changed (a `site_git` checkout)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 202, description: self::QUEUED_RESPONSE, content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: self::GIT_ERROR_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: self::BUSY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: self::CHANGE_UNAVAILABLE_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
        x: ['mcp-description' => 'Switches the checkout to another branch. Optional `path` defaults to `project` on DinD and '
            .'the document root of the main domain on FPM/LiteSpeed. Refused (422) when the working tree is dirty or the '
            .'remote has no such branch. '.self::MCP_QUEUED.' Use project_rebuild to redeploy without changing the branch.'],
    )]
    public function changeBranch(string $username, GitChangeBranchRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);
        $params = $request->validated();

        return $this->queuedOrDone($git, $user, ProjectRebuild::CHANGE_BRANCH, $params, fn () => $git->changeBranch($user, $params));
    }

    #[OA\Put(
        path: '/projects/{username}/git/update-credentials',
        description: 'Update git credentials for a directory. Optional `path` defaults to `project` on '
            .'DinD and the document root of the main domain on FPM/LiteSpeed. Sending `token` (including empty) updates stored '
            .'credentials. A non-empty token is first used to read the remote\'s branches, as connect does: when the remote '
            .'refuses it, or cannot be reached, the answer is 422 on `token` (git_token_refused, git_repository_unreachable or '
            .'git_repository_unreadable) and the stored token is kept. A public repository answers any token, so this does not '
            .'tell whether the token may manage webhooks. An empty token clears the stored one without reading the remote. '
            .'Omitting `token` is a no-op that returns status. When git cannot run in the project\'s container '
            .'(it is stopped, or refuses the exec), a sent token is stored all the same and `warning` says the checkout could not be '
            .'read, in place of its status.',
        summary: 'Update git credentials for a directory',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string'),
                new OA\Property(property: 'token', description: 'Access token, or the `vault:<key>` of a `git_token` vault entry.', type: 'string', nullable: true),
            ],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Credentials updated', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function updateCredentials(string $username, GitUpdateCredentialsRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->updateCredentials($user, $request->validated()));
    }

    #[OA\Post(
        path: '/projects/{username}/git/pull',
        description: 'Pull from the git remote. Optional `path` defaults to `project` on DinD and '
            .'the document root of the main domain on FPM/LiteSpeed. Body `strategy` is `ff` (default), `force` '
            .'(`reset --hard` origin/<branch> plus clean -fd), or `push_first`. `ff` fetches and fast-forwards, '
            .'and git alone decides whether the checkout allows it: untracked files (uploads, caches) and edits to '
            .'files the incoming commits leave alone do not block it. It is refused, naming the paths, when a local '
            .'edit or untracked file sits where an incoming commit writes, or when history has diverged '
            .'(for example after a force-push); the checkout is left as it was. `push_first` commits local changes, '
            .'merges and pushes: a push the repository turns down is a 422 with `problems[].code` `git_push_rejected` '
            .'or `git_push_unauthorized`, as POST /git/push answers, and HEAD goes back, with the files the merge '
            .'changed unless that would overwrite a local change. A remote that is gone, private or out of reach is refused '
            .'before anything is queued with 422 `problems[].code` `git_repository_not_found`, `git_token_refused`, '
            .'`git_repository_unreachable` or `git_repository_unreadable`, and a checkout deployed from a tag with '
            .'`git_ref_is_tag`. On a `site_git` checkout the pull '
            .'runs in the request: 200 with the checkout, or 422 for those refusals. '.self::QUEUED_ON_DEPLOY
            .' (`details.action: git_pull`); a refused pull fails the task the same way. '.self::BUSY
            .' Confirm with the operator before `force`.',
        summary: 'Pull from the git remote',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string'),
                new OA\Property(property: 'strategy', type: 'string', enum: ['ff', 'force', 'push_first']),
            ],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Pulled (a `site_git` checkout)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 202, description: self::QUEUED_RESPONSE, content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: self::GIT_ERROR_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: self::BUSY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: self::CHANGE_UNAVAILABLE_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
        x: ['mcp-description' => 'Pulls the connected branch. Optional `path` defaults to `project` on DinD and the document '
            .'root of the main domain on FPM/LiteSpeed. `strategy`: `ff` (default) fast-forwards and is refused when history '
            .'has diverged or a local edit or untracked file sits where an incoming commit writes; `force` is `reset --hard` '
            .'to origin plus clean -fd; `push_first` pushes local commits first, and a push the repository turns down is a '
            .'422 with problems[].code git_push_rejected or git_push_unauthorized. '
            .'Confirm with the operator before `force`. '.self::MCP_QUEUED],
    )]
    public function pull(string $username, GitPullRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);
        $params = $request->validated();

        return $this->queuedOrDone($git, $user, ProjectRebuild::GIT_PULL, $params, fn () => $git->pull($user, $params));
    }

    #[OA\Post(
        path: '/projects/{username}/git/push',
        description: 'Push local git changes. Optional `path` defaults to `project` on DinD and '
            .'the document root of the main domain on FPM/LiteSpeed. If the working tree is dirty this tool will commit all '
            .'changes itself, then push. Returns 422 `Pull first.` when behind the remote, and 422 `Git is managed by '
            .'deploy.` when managed_by is `deploy`; both carry `problems[].code` `git_invalid`. A push the repository turns down is a 422 with `problems[].code` '
            .'`git_push_rejected` (the branch moved on, or a protected branch or a server hook declined it) or '
            .'`git_push_unauthorized` (no token, or a token or deploy key that may not write). Nothing is pushed, '
            .'HEAD goes back to where it was, and what the push committed is uncommitted again; the files are not touched.',
        summary: 'Push local git changes',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string')],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Pushed', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: self::GIT_ERROR_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function push(string $username, GitPathRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);

        return $this->respond(fn () => $git->push($user, $request->validated()));
    }

    #[OA\Post(
        path: '/projects/{username}/git/revert',
        description: 'Revert local git changes. Optional `path` defaults to `project` on DinD and '
            .'the document root of the main domain on FPM/LiteSpeed. Runs `reset --hard` and `clean -fd` to `ref` (default '
            .'HEAD). Discards local changes. Confirm with the operator. 422 when `ref` names no commit in the checkout. '
            .'On a `site_git` checkout it runs in the request and the answer is 200 with the checkout. '
            .self::QUEUED_ON_DEPLOY.' (`details.action: revert`). '.self::BUSY,
        summary: 'Revert local git changes',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'path', description: 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).', type: 'string'),
                new OA\Property(property: 'ref', type: 'string'),
            ],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Reverted (a `site_git` checkout)', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 202, description: self::QUEUED_RESPONSE, content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object')],
            )),
            new OA\Response(response: 400, description: self::GIT_ERROR_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 409, description: self::BUSY_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ProjectConflictResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 503, description: self::CHANGE_UNAVAILABLE_RESPONSE, content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
        x: ['mcp-description' => 'Discards local changes: `reset --hard` and `clean -fd` to `ref` (default HEAD). Optional '
            .'`path` defaults to `project` on DinD and the document root of the main domain on FPM/LiteSpeed. Confirm with '
            .'the operator. '.self::MCP_QUEUED],
    )]
    public function revert(string $username, GitRevertRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);
        $params = $request->validated();

        return $this->queuedOrDone($git, $user, ProjectRebuild::REVERT, $params, fn () => $git->revert($user, $params));
    }

    #[OA\Post(
        path: '/projects/{username}/git/deploy-key',
        description: 'Create the project\'s SSH deploy key, or return the one it has: `public_key` is the line '
            .'to add to the repository as a read-only deploy key, then connect an SSH remote with git_connect. '
            .'The private key is stored encrypted and never returned. Host keys are pinned: github.com, '
            .'gitlab.com and bitbucket.org from their published keys; for another host pass `host` '
            .'(`git.example.com` or `git.example.com:2222`) and its keys are read once and pinned, with their '
            .'`fingerprints` returned to check. A `host` that resolves to an internal address, or does not '
            .'resolve at all, is refused 422 with `problems[{field: host, code: host_refused}]` before anything '
            .'is connected. 201 when the key was created, 200 when it existed; never '
            .'rotates (delete and create again for a new key).',
        summary: 'Create a git deploy key',
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'host', description: 'Optional. A git host other than github.com, gitlab.com or bitbucket.org to pin, with an optional :port.', type: 'string'),
            ],
        )),
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 201, description: 'Created', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'created', type: 'boolean'),
                    new OA\Property(property: 'public_key', type: 'string'),
                    new OA\Property(property: 'fingerprint', type: 'string'),
                    new OA\Property(property: 'hosts', type: 'array', items: new OA\Items(type: 'object', properties: [
                        new OA\Property(property: 'host', type: 'string'),
                        new OA\Property(property: 'pinned', type: 'string', enum: ['published', 'scanned']),
                        new OA\Property(property: 'fingerprints', type: 'array', items: new OA\Items(type: 'string')),
                    ])),
                ])],
            )),
            new OA\Response(response: 200, description: 'The key already existed'),
            new OA\Response(response: 404, description: 'Project not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, description: 'Validation error', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
        ],
    )]
    public function deployKey(string $username, GitDeployKeyRequest $request, GitActions $git): JsonResponse
    {
        $user = $this->projectOr404($username);
        $data = $git->deployKey($user, $request->validated());

        return new JsonResponse(['data' => $data], $data['created'] ? 201 : 200);
    }

    /**
     * The key the project has, in the shape the create answers it: reading it
     * back never makes one.
     */
    #[OA\Get(
        path: '/projects/{username}/git/deploy-key',
        description: 'Show the project\'s SSH deploy key: `public_key` is the line to add to the repository as a '
            .'read-only deploy key, with its `fingerprint` and the `hosts` a clone trusts (`pinned` is `published` or '
            .'`scanned`). `created` is false. It only reads, so it creates nothing: a project without a key answers '
            .'404. The private half is stored encrypted and never returned. This is the key POST '
            .'/projects/{username}/git/deploy-key made; delete and create again for a new one.',
        summary: 'Show a git deploy key',
        security: [['bearerAuth' => []]],
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The key it has', content: new OA\JsonContent(
                properties: [new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'created', type: 'boolean', example: false),
                    new OA\Property(property: 'public_key', type: 'string'),
                    new OA\Property(property: 'fingerprint', type: 'string'),
                    new OA\Property(property: 'hosts', type: 'array', items: new OA\Items(type: 'object', properties: [
                        new OA\Property(property: 'host', type: 'string'),
                        new OA\Property(property: 'pinned', type: 'string', enum: ['published', 'scanned']),
                        new OA\Property(property: 'fingerprints', type: 'array', items: new OA\Items(type: 'string')),
                    ])),
                ])],
            )),
            new OA\Response(response: 404, description: 'Project or deploy key not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function showDeployKey(string $username): JsonResponse
    {
        $key = DeployKey::show($this->projectOr404($username));

        return $key === null
            ? self::noDeployKey($username)
            : new JsonResponse(['data' => $key]);
    }

    #[OA\Delete(
        path: '/projects/{username}/git/deploy-key',
        description: 'Delete the project\'s SSH deploy key and the host keys pinned with it. SSH remotes stop '
            .'authenticating; remove the key from the repository too. 404 when the project has no deploy key. '
            .'The key pair is gone and the engine keeps no copy of the private half; this cannot be undone. Ask '
            .'the operator to confirm first.',
        summary: 'Delete a git deploy key',
        security: [['bearerAuth' => []]],
        tags: ['Git'],
        parameters: [new OA\Parameter(name: 'username', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 204, description: 'Deleted'),
            new OA\Response(response: 404, description: 'Project or deploy key not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
        ],
    )]
    public function deleteDeployKey(string $username): JsonResponse
    {
        $user = $this->projectOr404($username);
        if (! DeployKey::delete($user)) {
            return self::noDeployKey($username);
        }

        return new JsonResponse(null, 204);
    }

    /** 404 naming the project, as DELETE answers it. */
    private static function noDeployKey(string $username): JsonResponse
    {
        return new JsonResponse(['message' => "Project '{$username}' has no deploy key."], 404);
    }

    /**
     * 202 with the task when the change was queued with a rebuild; otherwise
     * the change, made here.
     *
     * @param  array<string, mixed>  $params
     */
    private function queuedOrDone(GitActions $git, User $user, string $action, array $params, callable $run): JsonResponse
    {
        try {
            $task = $git->queueRedeploy($user, $action, $params);
        } catch (GitException $e) {
            return self::refusal($e);
        }
        if ($task !== null) {
            return TaskResource::make($task)->response()->setStatusCode(202);
        }

        return $this->respond($run);
    }

    /** The action's data, or the git layer's refusal with the status it carries. */
    private function respond(callable $action): JsonResponse
    {
        try {
            return new JsonResponse(['data' => $action()]);
        } catch (GitException $e) {
            return self::refusal($e);
        }
    }

    /** A 409 names the deploy it waits for, as a busy rebuild's does: null when that is no task. */
    private static function refusal(GitException $e): JsonResponse
    {
        if ($e->problemCode === EnsureProjectNotSuspended::CODE) {
            return Refusal::json($e->httpStatus, 'project', EnsureProjectNotSuspended::CODE, $e->getMessage(), null);
        }
        $body = ['message' => $e->getMessage()];
        if ($e->httpStatus === 409) {
            $body['task_id'] = $e->taskId;
        }

        return new JsonResponse($body, $e->httpStatus);
    }
}
