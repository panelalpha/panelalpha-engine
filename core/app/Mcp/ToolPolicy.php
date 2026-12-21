<?php

namespace App\Mcp;

use App\Console\Commands\Mcp\GenerateApiToolsCommand;
use App\Mcp\Tools\Api\ApiTool;
use App\OpenApi\OperationSummaries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Throwable;

/**
 * Decides which tools the MCP server exposes, from config/mcp-tools.php. Filtering happens before registration,
 * so a tool that is off is not on the server at all and calling it returns "tool not found".
 */
class ToolPolicy
{
    public const MODE_READONLY = 'readonly';

    public const MODE_MODIFY = 'modify';

    public const MODE_FULL = 'full';

    /**
     * Verbs each permission mode permits. A read is allowed in every mode, and
     * so is an operation that only reads — see {@see readsOnly()}.
     *
     * `modify` removes DELETE routes only, not every `IsDestructive` tool: the
     * generator marks every write that way, so excluding them would empty it.
     */
    private const MODE_VERBS = [
        self::MODE_READONLY => ['GET'],
        self::MODE_MODIFY => ['GET', 'POST', 'PUT', 'PATCH'],
        self::MODE_FULL => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
    ];

    /**
     * Tools that hand out a live credential, labelled `secret` where a token's commands are chosen. The reads change
     * nothing, but a readonly client may look, not log in, so these start at modify: the admin login generated for
     * the deployed app, files such as docker-compose.panelalpha.yml that hold the app's database password,
     * wp-config.php's constants, among them DB_PASSWORD and the salts, WordPress's options, where plugins keep their
     * API keys and mail passwords, and a database export, which writes the application's data into a file the client
     * can download (WordPress's as much as MySQL's).
     *
     * A command run as the account hands out the same: `wp config get DB_PASSWORD` or `cat wp-config.php` print what
     * wp_config_get masks. What a command prints cannot be filtered reliably, so wp_cli_run and ssh_run are in this
     * class too; labelled `write`, a token given every write but no secret could read the salts through them.
     */
    public const CREDENTIAL_TOOLS = [
        'app_credentials_get',
        'file_download',
        'wp_config_list',
        'wp_config_get',
        'wp_option_list',
        'wp_option_get',
        'mysql_database_export',
        'wp_database_export',
        'wp_cli_run',
        'ssh_run',
        'wp_app_password_create',
        'wp_user_sso_create',
        'app_user_sso_create',
        'phpmyadmin_sso_token_create',
        'backup_item_download',
    ];

    /**
     * The argument a destructive tool must be called with, set to `true`.
     */
    public const CONFIRM_ARGUMENT = 'confirm';

    /**
     * Operations besides every DELETE that throw something away for good, so
     * an MCP call must carry `confirm: true` too. A purge empties the CDN's
     * copy of a site; there is no undo.
     *
     * The REST API is not changed: the panel calls the same routes and asks
     * its own user. The gate is the MCP tool's, see {@see requiresConfirmation()}.
     *
     * @var list<string>
     */
    public const CONFIRM_OPERATIONS = [
        'POST /projects/{username}/domains/{domain}/cdn/purge',
    ];

    /**
     * Whether an MCP call of this operation is refused with 422 `confirm_required` unless it sends `confirm:
     * true`: every DELETE, and {@see CONFIRM_OPERATIONS}. `mcp:tool:generate` and ApiTool both read it, so the
     * tool schema and the check cannot disagree.
     */
    public static function requiresConfirmation(string $method, string $path): bool
    {
        $method = strtoupper($method);

        return $method === 'DELETE' || in_array($method.' '.$path, self::CONFIRM_OPERATIONS, true);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private array $config = [])
    {
        $this->config = $config ?: McpScopeSettings::config();
    }

    /**
     * @param  array<int, class-string<Tool>>  $tools
     * @return array<int, class-string<Tool>>
     */
    public function filter(array $tools): array
    {
        $toolsets = $this->listOf('toolsets', 'all');
        $allowed = $this->listOf('tools');
        $denied = $this->listOf('denied');
        $regex = $this->regex();
        $mode = $this->mode();

        $kept = [];
        foreach ($tools as $class) {
            $name = $this->nameOf($class);

            if (
                $this->enabled($class, $name, $toolsets, $allowed)
                && $this->permittedBy($mode, $class)
                && ! $this->denied($name, $denied, $regex)
            ) {
                $kept[] = $class;
            }
        }

        return $kept;
    }

    /**
     * @param  class-string<Tool>  $class
     * @param  array<int, string>  $toolsets
     * @param  array<int, string>  $allowed
     */
    private function enabled(string $class, string $name, array $toolsets, array $allowed): bool
    {
        return $toolsets === []
            || in_array('all', $toolsets, true)
            || in_array($this->toolsetOf($class), $toolsets, true)
            || in_array($name, $allowed, true);
    }

    /**
     * @param  array<int, string>  $denied
     */
    private function denied(string $name, array $denied, ?string $regex): bool
    {
        return $this->matchesAny($name, $denied)
            || ($regex !== null && preg_match($regex, $name) === 1);
    }

    /**
     * The server's tool list in laravel/mcp's shape, from tools already
     * filtered. With tool search on, only the direct tools are listed and every
     * tool -- direct ones too, so a search never misses one -- sits in the
     * catalogue behind search_tools / execute_tools.
     *
     * @param  array<int, class-string<Tool>>  $tools
     * @return array<int|string, class-string<Tool>|array<int, class-string<Tool>>>
     */
    public function layout(array $tools): array
    {
        if (! filter_var($this->config['tool_search'] ?? false, FILTER_VALIDATE_BOOL)) {
            return $tools;
        }

        $patterns = $this->listOf('direct');
        $direct = array_values(array_filter(
            $tools,
            fn (string $class): bool => $this->matchesAny($this->nameOf($class), $patterns)
        ));

        if (count($direct) === count($tools)) {
            return $tools;
        }

        return [...$direct, ToolSearch::class => $tools];
    }

    /**
     * The group a tool belongs to: the namespace segment it sits in, which for
     * the generated tools is the OpenAPI tag their endpoint is documented
     * under (`Api\Projects\ProjectListTool` is `projects`). Hand-written tools
     * live directly under App\Mcp\Tools and are grouped as "engine".
     *
     * @param  class-string<Tool>  $class
     */
    public function toolsetOf(string $class): string
    {
        $relative = Str::after($class, 'App\\Mcp\\Tools\\');
        $segments = explode('\\', $relative);

        return count($segments) >= 3
            ? strtolower($segments[count($segments) - 2])
            : 'engine';
    }

    /**
     * @param  class-string<Tool>  $class
     */
    public function nameOf(string $class): string
    {
        return (new $class)->name();
    }

    /**
     * The HTTP verb behind a tool, or null when it is not an API tool. The two
     * hand-written tools only read, so they count as GET.
     *
     * @param  class-string<Tool>  $class
     */
    public function verbOf(string $class): string
    {
        $tool = new $class;

        return $tool instanceof ApiTool ? strtoupper($tool->httpMethod()) : 'GET';
    }

    /**
     * The OpenAPI summary of the operation behind a tool, or null when it is not an API tool or the operation has none.
     *
     * @param  class-string<Tool>  $class
     */
    public function summaryOf(string $class): ?string
    {
        $tool = new $class;

        return $tool instanceof ApiTool ? OperationSummaries::of($tool->operationKey()) : null;
    }

    /**
     * Whether a tool only reads, whatever verb it uses. Besides GET, that is an
     * operation that POSTs only to send a body (a git token has no business in a
     * query string): it carries `#[IsReadOnly]`, written at generation time from
     * {@see GenerateApiToolsCommand::READ_ONLY_OPERATIONS}.
     *
     * @param  class-string<Tool>  $class
     */
    public function readsOnly(string $class): bool
    {
        return $this->verbOf($class) === 'GET' || $this->declaresReadOnly($class);
    }

    /**
     * An unreadable annotation counts as a write, so it never widens what a mode allows.
     *
     * @param  class-string<Tool>  $class
     */
    private function declaresReadOnly(string $class): bool
    {
        try {
            return ((new $class)->annotations()['readOnlyHint'] ?? false) === true;
        } catch (Throwable $e) {
            Log::warning('Could not read the annotations of an MCP tool; treating it as a write.', [
                'tool' => $class,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * What a tool does to the server, for display: `read`, `write`, or `secret` for one that hands out a credential.
     *
     * @param  class-string<Tool>  $class
     */
    public function accessOf(string $class): string
    {
        if ($this->revealsCredential($class)) {
            return 'secret';
        }

        return $this->readsOnly($class) ? 'read' : 'write';
    }

    /**
     * @param  class-string<Tool>  $class
     */
    public function revealsCredential(string $class): bool
    {
        return in_array($this->nameOf($class), self::CREDENTIAL_TOOLS, true);
    }

    /**
     * Whether this configuration's ceiling lets the tool through, whatever
     * toolsets and denials then do with it.
     *
     * @param  class-string<Tool>  $class
     */
    public function permits(string $class): bool
    {
        return $this->permittedBy($this->mode(), $class);
    }

    /**
     * A read is allowed in every mode, so a read-only POST is admitted by readonly
     * rather than being filtered out for the verb it had to use.
     *
     * @param  class-string<Tool>  $class
     */
    private function permittedBy(string $mode, string $class): bool
    {
        if ($this->revealsCredential($class)) {
            return $mode !== self::MODE_READONLY;
        }

        return $this->readsOnly($class)
            || in_array($this->verbOf($class), self::MODE_VERBS[$mode], true);
    }

    /** An unknown mode falls back to readonly, so a bad setting never grants more than intended. */
    public function mode(): string
    {
        $mode = strtolower(trim((string) ($this->config['permission_mode'] ?? self::MODE_FULL)));

        if (! isset(self::MODE_VERBS[$mode])) {
            Log::warning('Unknown MCP_PERMISSION_MODE, falling back to readonly.', [
                'given' => $mode,
                'expected' => array_keys(self::MODE_VERBS),
            ]);

            return self::MODE_READONLY;
        }

        return $mode;
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAny(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    private function regex(): ?string
    {
        $raw = trim((string) ($this->config['denied_regex'] ?? ''));

        if ($raw === '') {
            return null;
        }

        $pattern = '/'.str_replace('/', '\\/', $raw).'/i';

        if (! self::compiles($pattern)) {
            Log::warning('MCP_DENIED_TOOLS_REGEX is not a valid regular expression and was ignored.', [
                'pattern' => $raw,
            ]);

            return null;
        }

        return $pattern;
    }

    private static function compiles(string $pattern): bool
    {
        try {
            return @preg_match($pattern, '') !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function listOf(string $key, string $default = ''): array
    {
        $raw = $this->config[$key] ?? $default;

        if (is_array($raw)) {
            $values = $raw;
        } else {
            $raw = trim((string) $raw);
            $values = $raw === '' ? [] : explode(',', $raw);
        }

        return array_values(array_filter(array_map(
            fn (mixed $v): string => strtolower(trim((string) $v)),
            $values
        ), fn (string $v): bool => $v !== ''));
    }
}
