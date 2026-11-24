<?php

namespace App\Mcp\Servers;

use App\Auth\TokenAbilities;
use App\Mcp\ToolPolicy;
use App\Mcp\Tools\MetricsLatestTool;
use App\Mcp\Tools\ProjectListSummaryTool;
use App\Mcp\ToolSearch\PagedToolSearch;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Laravel\Mcp\Transport\JsonRpcRequest;

#[Name('PanelAlpha Engine')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
    Manages this PanelAlpha engine: its hosting projects and the server.

    A **project** is one hosting account: its own container, domains, MySQL
    databases, FTP/SFTP accounts, cron jobs and files. Every tool takes it as
    `name` (`name: "shop"`). Results and older descriptions call the same value
    `username` or "user"; pass it back as `name`. A project record's own `name`
    field is an unused label. `mysql_user_*` (MySQL accounts) and `app_user_*`
    (accounts inside the deployed app) are not projects.

    Tool names are `<resource>_<action>`, never carrying parameters.

    Many tools change server state and some destroy data: deleting a project
    removes its container, files and databases; suspending takes its sites
    offline. Follow the annotations, and before any destructive call ask the
    operator what it will remove or overwrite and get an explicit yes -- on
    every server, not only a production one. When a description says a change
    cannot be undone, do not call it on an assumption.

    Deploys run in the background: `project_create`, `project_rebuild` and
    `project_deploy_archive` answer at once with a task `id`, and so do
    `git_pull`, `git_change_branch` and `git_revert` on a `managed_by: deploy`
    checkout. Follow it with `task_get` until it is completed, failed or
    cancelled; never start another deploy while it runs.

    After a change, read the state back before reporting it: the object with
    its `*_get` or `*_list` tool, the task with `task_get`, the app with
    `app_health_check`. Report what the engine answered, not what was asked
    for.

    A token may make 60 MCP requests a minute; past that a call answers a
    JSON-RPC error with `retry_after` seconds to wait.

    Never ask for a password or a token in the chat. Create a paste page with
    `vault_secret_create` and give the operator its `url`; pass the returned
    `vault:<key>` wherever the secret goes.

    Git on a project starts with `git_status`. On `managed_by: deploy` a
    pull, branch change or revert rebuilds the app after it, as the task
    above; `project_rebuild` redeploys without changing the checkout. On
    `site_git` the git tools change the checkout and rebuild nothing. `git_push`
    commits a dirty tree itself; confirm first.

    WordPress migrations (`wordpress_migration_*`) are queued and slow: minutes
    to hours. Poll `wordpress_migration_get` every 1-2 minutes until `status`
    is `completed`, `failed` or `cancelled`; `progress.percent` covers the
    whole run. Do not start a second one while one is `running`;
    `wordpress_migration_resume` accepts `failed` or `stale` ones,
    `wordpress_migration_cancel` removes what an import made. Run
    `wordpress_migration_test` with the same arguments first; on
    `login_failed` offer `method: manual_plugin` with a token from
    `wordpress_migration_package_create`.

    Only the everyday tools are listed. Find any other (MySQL, FTP, cron,
    backups, firewall, system settings, ...) with `search_tools`, e.g.
    `mysql user`, and run it with `execute_tools` using the exact name and
    arguments returned. Not found means the operator has not enabled it.
    MARKDOWN)]
class EngineServer extends Server
{
    /**
     * Protocol versions this server will speak.
     *
     * Left at the package default, which is every version it implements:
     * 2025-11-25, 2025-06-18, 2025-03-26 and 2024-11-05. The last of those is
     * what the previous hand-rolled server advertised, so clients configured
     * against it keep working untouched; the server now negotiates upwards
     * instead of answering 2024-11-05 to everyone.
     *
     * Note for a later bump: laravel/mcp 1.x drops the `initialize` handshake
     * entirely (MCP 2026-07-28 replaces it with discovery via request _meta)
     * and ships no Initialize handler, so moving to 1.x is a breaking change
     * for every existing client, not a drop-in upgrade.
     */

    /**
     * The tools registered with this MCP server.
     *
     * The two hand-written summaries, plus one generated tool per documented
     * engine API operation. Their names come from app/Mcp/tool-names.php. The generated list is built by
     * `php artisan mcp:tool:generate` from the OpenAPI document, so the
     * tool surface follows the API's own #[OA\...] attributes rather than
     * drifting from them.
     *
     * The constructor filters this and, with tool search on, regroups it under
     * ToolSearch::class (see ToolPolicy::layout()). The default value stays a
     * plain list, since ToolRegistry reads it.
     *
     * @var array<int|string, class-string<Tool>|Tool|array<int, class-string<Tool>>>
     */
    protected array $tools = [
        MetricsLatestTool::class,
        ProjectListSummaryTool::class,
    ];

    // One page over the whole catalogue: Cursor and Codex ignore nextCursor
    // and lose every tool past the first page. Both properties matter —
    // perPage() is min($requested ?? $default, $max).
    public int $maxPaginationLength = 1000;

    public int $defaultPaginationLength = 1000;

    private ?PagedToolSearch $catalogue = null;

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $generated = __DIR__.'/../Tools/Api/generated-tools.php';

        if (is_file($generated)) {
            $this->tools = array_merge($this->tools, require $generated);
        }

        // Applied before registration, not at listing time: a tool that config
        // switches off is absent from the server, so calling it by name fails
        // rather than merely being hidden from tools/list.
        $this->tools = (new ToolPolicy)->filter($this->tools);

        // Then what this token may reach. The package resolves this class
        // inside the route's own middleware pipeline, so the caller is already
        // authenticated here — which is what makes a per-token tools/list
        // possible rather than one list for everyone and a refusal later.
        $this->tools = TokenAbilities::forCurrentRequest()->filterTools($this->tools);

        // Last, so the catalogue holds exactly what the filters above left.
        $this->tools = (new ToolPolicy)->layout($this->tools);

        // The package builds a plain ToolSearch from that key, whose
        // search_tools cannot page; register the paged pair in its place.
        if (isset($this->tools[ToolSearch::class])) {
            $this->catalogue = new PagedToolSearch($this->tools[ToolSearch::class]);
            unset($this->tools[ToolSearch::class]);
            $this->tools = [...$this->tools, ...$this->catalogue->tools()];
        }
    }

    protected function handleInitializeMessage(JsonRpcRequest $request, ServerContext $context): void
    {
        // The areas come from what this caller's catalogue holds, so the list
        // cannot go stale and never names tools the token cannot reach.
        if ($this->catalogue !== null) {
            $context->instructions = rtrim($context->instructions)."\n".$this->catalogue->areasLine();
        }

        parent::handleInitializeMessage($request, $context);
    }
}
