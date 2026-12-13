<?php

namespace App\Mcp\Servers;

use App\Auth\TokenAbilities;
use App\Mcp\Methods\Initialize;
use App\Mcp\ToolPolicy;
use App\Mcp\Tools\MetricsLatestTool;
use App\Mcp\Tools\ProjectListSummaryTool;
use App\Mcp\ToolSearch\PagedToolSearch;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

#[Name('PanelAlpha Engine')]
#[Instructions(<<<'MARKDOWN'
    Manages this PanelAlpha engine: its hosting projects and the server.

    A **project** is one hosting account: its own container, domains, MySQL
    and PostgreSQL databases, FTP/SFTP accounts, cron jobs and files. Every tool takes it as
    `name` (`name: "shop"`). Results and older descriptions call the same value
    `username` or "user"; pass it back as `name`. A project record's own `name`
    field is an unused label. `mysql_user_*` (MySQL accounts), `pgsql_user_*`
    (PostgreSQL accounts) and `app_user_*` (accounts inside the deployed app)
    are not projects.

    Tool names are `<resource>_<action>`, never carrying parameters.

    Many tools change server state and some destroy data: deleting a project
    removes its container, files and databases; suspending takes its sites
    offline. Follow the annotations, and before any destructive call ask the
    operator what it will remove or overwrite and get an explicit yes -- on
    every server, not only a production one. When a description says a change
    cannot be undone, do not call it on an assumption. Every delete, remove,
    revoke and purge tool takes `confirm`: send `true` only after that yes;
    without it the call is refused (422 `confirm_required`) and nothing runs.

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
    `login_failed` ask for the right wp-admin login, on `plugin_outdated` ask
    the operator to deactivate the retired wordpress-migrator on the source.
    The engine installs PanelAlpha Migrator on both sites itself.

    Only the everyday tools are listed. Find any other (MySQL, PostgreSQL, FTP, cron,
    backups, firewall, system settings, ...) with `search_tools`, e.g.
    `mysql user`, and run it with `execute_tools` using the exact name and
    arguments returned. Not found means the operator has not enabled it.
    That includes tools named above that are not in your tool list, such as
    `vault_secret_create`, the `git_*` and the `wordpress_migration_*` tools:
    calling them directly answers "Tool not found".
    The `pgsql_*` tools answer `pgsql_not_enabled` while the operator has
    PostgreSQL turned off on this engine (`pae configure pgsql`).
    MARKDOWN)]
class EngineServer extends Server
{
    /**
     * The two hand-written summaries plus one generated tool per documented API operation (`php artisan
     * mcp:tool:generate`, named in app/Mcp/tool-names.php).
     *
     * The constructor filters this and, with tool search on, regroups it under ToolSearch::class (see
     * ToolPolicy::layout()). The default stays a plain list, since ToolRegistry reads it.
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

    /**
     * laravel/mcp 1.x answers initialize for 2025-03-26 to 2025-11-25 and serves 2026-07-28 through
     * server/discover; {@see Initialize} adds 2024-11-05 back.
     */
    protected function boot(): void
    {
        // serverInfo.version is the engine release REST reports (system/info), not a fixed 1.0.0.
        $this->version = (string) config('system.version');
        $this->addMethod('initialize', Initialize::class);
    }

    /** The instructions name the areas of this caller's own catalogue, so they never name a tool it cannot reach. */
    public function createContext(): ServerContext
    {
        $context = parent::createContext();

        if ($this->catalogue !== null) {
            $context->instructions = rtrim($context->instructions)."\n".$this->catalogue->areasLine();
        }

        return $context;
    }

    /**
     * A method that answers with several messages (execute_tools: its progress notifications, then the result) is sent
     * as an event stream. A client whose Accept does not take `text/event-stream` cannot read that, so it gets the
     * final response alone as JSON, as streamable HTTP lets a server answer.
     */
    protected function handleMessage(JsonRpcRequest $request, ServerContext $context): void
    {
        if ($this->clientReadsEventStreams()) {
            parent::handleMessage($request, $context);

            return;
        }

        $response = $this->runMethodHandle($request, $context);
        if (! is_iterable($response)) {
            $this->send($response, $context, $request);

            return;
        }

        $final = null;
        foreach ($response as $message) {
            // Notifications carry no id; the response to this request does.
            if (array_key_exists('id', $message->content)) {
                $final = $message;
            }
        }
        if ($final instanceof JsonRpcResponse) {
            $this->send($final, $context, $request);
        }
    }

    /**
     * Whether the client takes an event stream: no Accept, or one naming text/event-stream, any text type or any type.
     * Only HTTP has a choice. The Accept the client sent is read from the request's server variables, as the route's
     * middleware sets the header itself to JSON so that errors render as JSON.
     */
    private function clientReadsEventStreams(): bool
    {
        if (! $this->transport instanceof HttpTransport) {
            return true;
        }

        $accept = trim((string) request()->server->get('HTTP_ACCEPT', ''));
        if ($accept === '') {
            return true;
        }

        foreach (explode(',', $accept) as $range) {
            $type = strtolower(trim(explode(';', $range, 2)[0]));
            if (in_array($type, ['text/event-stream', 'text/*', '*/*'], true)) {
                return true;
            }
        }

        return false;
    }
}
