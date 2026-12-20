<?php

namespace App\Mcp\Tools\Api;

use App\Auth\TokenAbilities;
use App\Lib\Findings\Hints\FindingPresenter;
use App\Mcp\BlankArguments;
use App\Mcp\ToolPolicy;
use App\Mcp\Tools\Concerns\OmitsTitle;
use App\Models\User;
use App\Rules\RuleExpectation;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\JsonSchema\JsonSchema as JsonSchemaFactory;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Base for the generated one-tool-per-endpoint API surface. Method and path are constants written by
 * mcp:tool:generate, and only declared parameters are substituted into them, so there is no caller-supplied
 * path to traverse out of.
 *
 * Calls go through the router in-process: no loopback HTTP, no second TLS handshake, no way to reach another
 * host. The caller's bearer token is forwarded, so the API's own auth still decides the outcome.
 */
abstract class ApiTool extends Tool
{
    use OmitsTitle;

    /**
     * Marks a sub-request as coming from an MCP tool, so an endpoint that records which surface asked (a bug
     * report) can tell. Nothing authorises on it, and a REST caller may set it too.
     */
    public const VIA_HEADER = 'X-PanelAlpha-Via';

    public const VIA_MCP = 'mcp';

    /** Marks a request as this class's own in-process dispatch. */
    public const VIA_ATTRIBUTE = 'panelalpha.via_mcp';

    /**
     * Largest result any tool returns. Tools that are big by nature page
     * well under it (deploy_log_get's max_bytes, DownloadWindow); this is the
     * backstop for the rest -- an ssh_run that cats a log, a huge listing --
     * so they answer with what to narrow instead of a result the client
     * cannot take.
     */
    public const MAX_RESULT_BYTES = 262144;

    /** The page-size argument a too-big result is answered with a smaller one of. */
    private const PAGE_LIMIT = 'limit';

    /** The id cursor a page starts after. */
    private const PAGE_CURSOR = 'after_id';

    /** The HTTP verb this tool performs. */
    abstract protected function method(): string;

    /**
     * The verb, readable from outside. ToolPolicy needs it to apply
     * MCP_PERMISSION_MODE: the readOnly/destructive annotations cannot tell a
     * DELETE from a PUT, and "modify" has to allow one and not the other.
     */
    public function httpMethod(): string
    {
        return $this->method();
    }

    /** The API path, relative to /api, with {placeholders} for path parameters. */
    abstract protected function path(): string;

    /** The `VERB /path` operation this tool performs, as the API names it. */
    public function operationKey(): string
    {
        return $this->httpMethod() . ' ' . $this->path();
    }

    public function requiresConfirmation(): bool
    {
        return ToolPolicy::requiresConfirmation($this->httpMethod(), $this->path());
    }

    /**
     * The tool argument carrying the project username, or null for an endpoint
     * that is not about one project. A create names the new project in its body.
     */
    public function projectArgument(): ?string
    {
        if (in_array('username', $this->pathParams(), true)) {
            return $this->argument('username');
        }
        if ($this->httpMethod() !== 'POST' || ! in_array($this->path(), ['/projects', '/users'], true)) {
            return null;
        }
        foreach (['name', 'username'] as $field) {
            if (in_array($field, $this->bodyParams(), true)) {
                return $this->argument($field);
            }
        }

        return null;
    }

    /** @return array<int, string> Names of parameters substituted into the path. */
    protected function pathParams(): array
    {
        return [];
    }

    /** @return array<int, string> Names of parameters sent as query string. */
    protected function queryParams(): array
    {
        return [];
    }

    /** @return array<int, string> Names of parameters sent in the JSON body. */
    protected function bodyParams(): array
    {
        return [];
    }

    /**
     * Names of the endpoint's multipart file fields. Each one is exposed to the
     * model as the virtual arguments {@see UploadArguments} describes, and the
     * call goes out as multipart/form-data instead of JSON.
     *
     * @return array<int, string>
     */
    protected function fileParams(): array
    {
        return [];
    }

    /**
     * Whether the endpoint answers with a file. Such a tool takes the
     * {@see DownloadWindow} arguments and returns the file one window at a time.
     */
    protected function returnsFile(): bool
    {
        return false;
    }

    /**
     * Parameters the tool exposes under a different name than the API knows them by: tool argument => API
     * parameter. The project is `username` in the API and `name` in the tools. The declarations above use the
     * API's names, the schema and the rules the tool's, and dispatch() translates between them.
     *
     * @return array<string, string>
     */
    protected function argumentNames(): array
    {
        return [];
    }

    /**
     * Former names of this tool's arguments, still accepted so a client written
     * against the old schema keeps working, but not advertised: alias => the
     * argument that replaced it. See the generator's LEGACY_ARGUMENT_NAMES.
     *
     * @return array<string, string>
     */
    protected function argumentAliases(): array
    {
        return [];
    }

    /**
     * Values sent when the caller leaves a parameter out, keyed by API name.
     * Generated from `x-mcp-default` on the OpenAPI property, so an agent can
     * get a different default from a REST caller where that fits.
     *
     * @return array<string, string>
     */
    protected function defaults(): array
    {
        return [];
    }

    /** The name the tool exposes for an API parameter. */
    public function argument(string $apiName): string
    {
        return array_search($apiName, $this->argumentNames(), true) ?: $apiName;
    }

    /**
     * A malformed upload argument (an InvalidArgumentException) is the caller's
     * mistake, not an incident: it is answered without being reported.
     *
     * The tool's own rules judge the arguments as a REST request's input reaches its rules, with blanks null, while
     * the values sent on are the ones the caller gave: the sub-request passes REST's input middleware itself, which
     * knows the fields and routes that keep a blank or its whitespace.
     */
    public function handle(Request $request): Response
    {
        [$sent, $aliasProblems] = $this->withArgumentAliases($request->all());
        $arguments = BlankArguments::asNull($sent);
        if (($refusal = $this->unconfirmedRefusal($arguments)) !== null) {
            return $refusal;
        }

        $validator = Validator::make($this->withBooleanIntegersSpelled($arguments), $this->rules());
        $problems = [
            ...$aliasProblems,
            ...$this->unknownArgumentProblems($arguments),
            ...$this->pathSegmentProblems($arguments),
            ...($validator->fails() ? RuleExpectation::problems($validator) : []),
        ];
        if ($problems !== []) {
            return $this->argumentRefusal($problems);
        }

        $input = $this->apiInput(array_intersect_key($sent, $validator->validated()));

        try {
            $response = $this->dispatch($input);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return Response::error('The API call failed: ' . $e->getMessage());
        }

        return $this->toolResult($response, $input);
    }

    /**
     * Laravel's `integer` takes JSON true as 1, so a boolean sent for an integer argument is validated as the word it
     * is, which `integer` refuses like any other word.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function withBooleanIntegersSpelled(array $arguments): array
    {
        foreach ($this->argumentTypes() as $argument => $type) {
            if ($type === 'integer' && is_bool($arguments[$argument] ?? null)) {
                $arguments[$argument] = $arguments[$argument] ? 'true' : 'false';
            }
        }

        return $arguments;
    }

    /**
     * The arguments under the names the tool exposes: one sent by a former name
     * is taken as the argument that replaced it, so a client written against
     * the old schema keeps working. The value is then validated, dispatched and
     * reported under the argument, never under the alias.
     *
     * A call sending both is refused: two values for one parameter cannot be
     * told apart, and picking one silently would drop what the caller meant.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: array<string, mixed>, 1: list<array{field: string, code: string, message: string}>}
     */
    private function withArgumentAliases(array $arguments): array
    {
        $aliases = $this->argumentAliases();
        if ($aliases === []) {
            return [$arguments, []];
        }

        $problems = [];
        foreach ($aliases as $alias => $argument) {
            if (!array_key_exists($alias, $arguments)) {
                continue;
            }

            $value = $arguments[$alias];
            unset($arguments[$alias]);

            if (array_key_exists($argument, $arguments)) {
                $problems[] = [
                    'field' => $argument,
                    'code' => $argument . '_alias_conflict',
                    'message' => "`{$alias}` is an old name for `{$argument}`. Send one of them, not both.",
                ];

                continue;
            }

            $arguments[$argument] = $value;
        }

        return [$arguments, $problems];
    }

    /**
     * A destructive call without `confirm: true` is refused before its other
     * arguments are even looked at, with the 422 `confirm_required` an API
     * refusal comes back in (backup_restore's own). Only a JSON `true` counts:
     * a model that sends "yes" or 1 has not been told what it is confirming.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function unconfirmedRefusal(array $arguments): ?Response
    {
        $confirm = ToolPolicy::CONFIRM_ARGUMENT;
        if (! $this->requiresConfirmation() || ($arguments[$confirm] ?? null) === true) {
            return null;
        }

        return $this->argumentRefusal([[
            'field' => $confirm,
            'code' => $confirm . '_required',
            'message' => "`{$this->name()}` cannot be undone, so it runs only with `{$confirm}: true`. "
                . 'Tell the operator what will be lost, and call it again with `confirm: true` once they agree.',
            'expected' => 'true',
            'examples' => ['true'],
        ]]);
    }

    /**
     * An argument the tool does not take is refused rather than dropped, naming the
     * tool's own argument where the caller sent the API's name for it.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<array{field: string, code: string, message: string}>
     */
    private function unknownArgumentProblems(array $arguments): array
    {
        $unknown = array_diff(array_map('strval', array_keys($arguments)), array_keys($this->rules()));

        return array_values(array_map(fn (string $name): array => [
            'field' => $name,
            'code' => 'unknown_field',
            'message' => $this->unknownArgumentMessage($name),
        ], $unknown));
    }

    /**
     * A path argument fills one segment of the endpoint's path, and no route takes a slash in one, so an
     * argument holding one is refused rather than reaching another route.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<array{field: string, code: string, message: string}>
     */
    private function pathSegmentProblems(array $arguments): array
    {
        $problems = [];
        foreach ($this->pathParams() as $name) {
            $argument = $this->argument($name);
            $value = $arguments[$argument] ?? null;
            if (! is_string($value) || ! self::isNoPathSegment($value)) {
                continue;
            }
            $problems[] = [
                'field' => $argument,
                'code' => $argument.'_invalid',
                'message' => "`{$argument}` names one item: it may not hold / or \\, or be . or ..",
            ];
        }

        return $problems;
    }

    private static function isNoPathSegment(string $value): bool
    {
        return $value === '.' || $value === '..' || strpbrk($value, '/\\') !== false;
    }

    private function unknownArgumentMessage(string $name): string
    {
        $message = "`{$name}` is not an argument of this tool.";
        $argument = $this->argument($name);

        return $argument === $name ? $message : $message . " Pass it as `{$argument}`.";
    }

    /**
     * The same {status, data} envelope an API refusal comes back in, so a client
     * reads a bad argument the way it reads a 422 from the endpoint.
     *
     * @param  list<array<string, mixed>>  $problems
     */
    private function argumentRefusal(array $problems): Response
    {
        $errors = [];
        foreach ($problems as $problem) {
            $errors[(string) $problem['field']][] = (string) $problem['message'];
        }

        return Response::error($this->encode([
            'status' => 422,
            'data' => [
                'message' => (string) $problems[0]['message'],
                'errors' => $errors,
                'problems' => FindingPresenter::problems($problems, null),
            ],
        ]));
    }

    /**
     * A file or a stream is answered before decoding: getContent() is false for
     * both, so they would read as {data: null}.
     *
     * @param array<string, mixed> $input
     */
    private function toolResult(SymfonyResponse $response, array $input): Response
    {
        if ($response instanceof BinaryFileResponse) {
            return $this->fileResult($response, (int)($input['offset'] ?? 0), (int)($input['length'] ?? DownloadWindow::MAX_BYTES));
        }
        if ($response instanceof StreamedResponse) {
            return Response::error('This endpoint streams its response, which cannot be relayed over MCP. Use the non-streaming equivalent (e.g. task_log_list).');
        }

        return $this->jsonResult($response, $input);
    }

    /**
     * A 4xx/5xx from the API is the tool failing, not the transport: it comes back
     * as a tool error so the model retries or reports rather than reading the error
     * body as a successful result.
     *
     * @param array<string, mixed> $input
     */
    private function jsonResult(SymfonyResponse $response, array $input): Response
    {
        $body = $this->decode($response);
        $status = $response->getStatusCode();
        if ($status >= 400 && $status < 500) {
            $body = $this->errorBody($response, $body);
        }

        $payload = ['status' => $status, 'data' => $body];

        $size = strlen($this->encode($payload));
        if ($size > self::MAX_RESULT_BYTES) {
            return Response::error($this->oversizeMessage($size, $input, $body));
        }

        return $status >= 400
            ? Response::error($this->encode($payload))
            : Response::json($payload);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function oversizeMessage(int $size, array $input, mixed $body): string
    {
        $over = sprintf(
            'The result is %d KB, over the %d KB a tool returns. ',
            intdiv($size, 1024),
            intdiv(self::MAX_RESULT_BYTES, 1024)
        );

        return $over . ($this->smallerPageHint($size, $input, $body) ?? 'Ask for less: use the paging or filter '
            . 'arguments this tool has, or for command output pipe it through head, tail or grep.');
    }

    /**
     * For a tool that pages by `limit`: a page size that fits, sized from this
     * one, and the `after_id` cursor to send again, since nothing of this page was.
     * Sized from the rows the page held: scaled from a limit above them, it would not fit either.
     * Null when the page cannot get smaller.
     *
     * @param array<string, mixed> $input
     */
    private function smallerPageHint(int $size, array $input, mixed $body): ?string
    {
        if (!in_array(self::PAGE_LIMIT, $this->queryParams(), true)) {
            return null;
        }
        $limit = is_numeric($input[self::PAGE_LIMIT] ?? null) ? (int) $input[self::PAGE_LIMIT] : null;
        $rows = self::rowsReturned($body);
        $held = $limit === null || $rows === null ? $limit : min($limit, $rows);
        if ($held !== null && $held <= 1) {
            return null;
        }

        return 'Call again with ' . $this->smallerLimit($limit, $held, $size) . $this->sameCursor($input) . '.';
    }

    private function smallerLimit(?int $limit, ?int $held, int $size): string
    {
        $name = $this->argument(self::PAGE_LIMIT);
        if ($limit === null || $held === null) {
            return "a smaller `{$name}`";
        }

        return sprintf('`%s` %d or less (this call asked for %d)', $name, self::pageThatFits($held, $size), $limit);
    }

    /** The rows of a page: its `data` list, or the body when that is the list. Null for any other body. */
    private static function rowsReturned(mixed $body): ?int
    {
        $rows = is_object($body) && property_exists($body, 'data') ? $body->data : $body;

        return is_array($rows) ? count($rows) : null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function sameCursor(array $input): string
    {
        if (!in_array(self::PAGE_CURSOR, $this->queryParams(), true)) {
            return '';
        }

        return sprintf(
            ' and `%s` %d again, since nothing of this page was returned',
            $this->argument(self::PAGE_CURSOR),
            (int) ($input[self::PAGE_CURSOR] ?? 0)
        );
    }

    /** Half the rows that would have fit, so the next page has room for longer ones. */
    private static function pageThatFits(int $rows, int $size): int
    {
        return max(1, intdiv($rows * self::MAX_RESULT_BYTES, $size * 2));
    }

    /**
     * An error body names fields as the API knows them; the caller sent the
     * tool's names. The arrays withArgumentNames() renames are what an
     * associative decode gives; a body that is not a JSON object is relayed
     * as it came.
     */
    private function errorBody(SymfonyResponse $response, mixed $body): mixed
    {
        $decoded = json_decode((string)$response->getContent(), true);

        return is_array($decoded) ? $this->withArgumentNames($decoded) : $body;
    }

    /**
     * An error body names fields as the API knows them; the caller sent the
     * tool's names. Rename `errors` keys, `problems[].field`, the field prefix
     * of `problems[].code` (`username_invalid` -> `name_invalid`), and the
     * field where the messages of those entries spell it out.
     *
     * @param array<mixed> $body
     * @return array<mixed>
     */
    protected function withArgumentNames(array $body): array
    {
        $toTool = array_flip($this->argumentNames());
        if ($toTool === []) {
            return $body;
        }

        $messages = [];
        if (is_array($body['errors'] ?? null)) {
            $body['errors'] = self::errorsByToolName($body['errors'], $toTool, $messages);
        }
        if (is_array($body['problems'] ?? null)) {
            $body['problems'] = self::problemsByToolName($body['problems'], $toTool, $messages);
        }
        if (is_string($body['message'] ?? null)) {
            $body['message'] = self::leadingMessageRenamed($body['message'], $messages);
        }

        return $body;
    }

    /**
     * @param array<mixed> $errors
     * @param array<string, string> $toTool
     * @param array<string, string> $messages original message => renamed, filled in
     * @return array<string, mixed>
     */
    private static function errorsByToolName(array $errors, array $toTool, array &$messages): array
    {
        $renamed = [];
        foreach ($errors as $field => $fieldMessages) {
            $to = self::toolField((string) $field, $toTool);
            if ($to !== (string) $field && is_array($fieldMessages)) {
                $fieldMessages = array_map(
                    static fn (mixed $m): mixed => is_string($m) ? $messages[$m] = self::fieldRenamedIn($m, (string) $field, $to) : $m,
                    $fieldMessages
                );
            }
            $renamed[$to] = $fieldMessages;
        }

        return $renamed;
    }

    /**
     * @param array<mixed> $problems
     * @param array<string, string> $toTool
     * @param array<string, string> $messages original message => renamed, filled in
     * @return array<mixed>
     */
    private static function problemsByToolName(array $problems, array $toTool, array &$messages): array
    {
        foreach ($problems as $i => $problem) {
            if (!is_array($problem) || !is_string($problem['field'] ?? null)) {
                continue;
            }
            $from = $problem['field'];
            $to = self::toolField($from, $toTool);
            if ($to === $from) {
                continue;
            }
            $problems[$i]['field'] = $to;
            $prefix = Str::snake($from) . '_';
            if (is_string($problem['code'] ?? null) && str_starts_with($problem['code'], $prefix)) {
                $problems[$i]['code'] = Str::snake($to) . '_' . substr($problem['code'], strlen($prefix));
            }
            if (is_string($problem['message'] ?? null)) {
                $problems[$i]['message'] = $messages[$problem['message']] = self::fieldRenamedIn($problem['message'], $from, $to);
            }
        }

        return $problems;
    }

    /**
     * The API field, as a word of the message or as a validation message spells
     * an attribute (underscores as spaces), under the tool's name.
     */
    private static function fieldRenamedIn(string $message, string $from, string $to): string
    {
        $from = explode('.', $from, 2)[0];
        $to = explode('.', $to, 2)[0];
        $spellings = [$from => $to];
        if (str_contains($from, '_')) {
            $spellings[str_replace('_', ' ', $from)] = str_replace('_', ' ', $to);
        }
        $pattern = '/(?<![\w])(' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), array_keys($spellings))) . ')(?![\w])/';

        return preg_replace_callback($pattern, static fn (array $m): string => $spellings[$m[1]], $message) ?? $message;
    }

    /**
     * The top-level message is the first field message, perhaps followed by a
     * count of the others, so it is renamed the way that message was.
     *
     * @param array<string, string> $messages original message => renamed
     */
    private static function leadingMessageRenamed(string $message, array $messages): string
    {
        foreach ($messages as $original => $renamed) {
            if ($original !== '' && str_starts_with($message, $original)) {
                return $renamed . substr($message, strlen($original));
            }
        }

        return $message;
    }

    /**
     * An API field (or `field.sub` path) under the tool's argument name.
     *
     * @param array<string, string> $toTool
     */
    private static function toolField(string $field, array $toTool): string
    {
        $head = explode('.', $field, 2);

        return isset($toTool[$head[0]]) ? $toTool[$head[0]] . (isset($head[1]) ? '.' . $head[1] : '') : $field;
    }

    /**
     * Validation rules derived from the declared parameters. The generated
     * schema() already describes types to the model; this is the enforcement.
     * Every forwarded parameter gets a rule, if only `sometimes`: validate()
     * returns only the keys it has rules for, and the API checks the values itself.
     *
     * @return array<string, string>
     */
    protected function rules(): array
    {
        $types = $this->argumentTypes();
        $rules = [];

        foreach ($this->pathParams() as $name) {
            $argument = $this->argument($name);
            $rules[$argument] = self::typed('required', $types[$argument] ?? null);
        }

        foreach ([...$this->queryParams(), ...$this->bodyParams()] as $name) {
            $argument = $this->argument($name);
            $rules[$argument] ??= self::typed('sometimes', $types[$argument] ?? null);
        }
        foreach ($this->fileParams() as $param) {
            foreach (UploadArguments::virtualNames($param) as $name) {
                $rules[$name] ??= self::typed('sometimes', $types[$name] ?? null);
            }
        }
        if ($this->returnsFile()) {
            $rules = DownloadWindow::rules() + $rules;
        }
        // Checked in handle() before validation; listed so it is not refused as unknown.
        // Not forwarded: it is the tool's argument, not the endpoint's, unless the endpoint declares it too.
        if ($this->requiresConfirmation()) {
            $rules[ToolPolicy::CONFIRM_ARGUMENT] ??= 'required|boolean';
        }

        return $rules;
    }

    /**
     * The presence rule joined to the schema type, so a wrong-typed value is
     * refused here. Null stays admitted unless the argument is required.
     */
    private static function typed(string $presence, ?string $type): string
    {
        if ($type === null) {
            return $presence;
        }

        return $presence . '|' . ($presence === 'required' ? $type : 'nullable|' . $type);
    }

    /**
     * The validation rule for each argument's JSON type.
     *
     * @return array<string, string>
     */
    private function argumentTypes(): array
    {
        $types = [];
        foreach ($this->schemaProperties() as $argument => $definition) {
            $type = self::laravelType($definition['type'] ?? null);
            if ($type !== null) {
                $types[(string)$argument] = $type;
            }
        }

        return $types;
    }

    /** A JSON object arrives as an array too, so both take Laravel's `array` rule. */
    private static function laravelType(mixed $declared): ?string
    {
        foreach ((array)$declared as $type) {
            $rule = match ($type) {
                'string' => 'string',
                'integer' => 'integer',
                'number' => 'numeric',
                'boolean' => 'boolean',
                'array', 'object' => 'array',
                default => null,
            };
            if ($rule !== null) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * The validated arguments keyed by the API's parameter names, so the
     * path, query and body declarations can be applied to them as they are.
     * Built from the original rather than edited in place: a tool's `name` is
     * the API's `username` while its `new_dbuser` is the API's `name`.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    protected function apiInput(array $input): array
    {
        $renamed = $this->argumentNames();
        $out = [];

        foreach ($input as $argument => $value) {
            $out[$renamed[$argument] ?? $argument] = $value;
        }

        $defaults = $this->defaults();
        if ($defaults !== []) {
            $out = $this->withDefaultsForOmitted($out, $defaults);
        }

        return $out + $defaults;
    }

    /**
     * A null the schema does not admit is an omitted argument, so the default applies.
     * Where the schema admits null, null has a meaning of its own and is kept.
     *
     * @param array<string, mixed> $input
     * @param array<string, string> $defaults
     * @return array<string, mixed>
     */
    private function withDefaultsForOmitted(array $input, array $defaults): array
    {
        $nullable = array_flip($this->nullableParams());
        foreach ($defaults as $name => $default) {
            if (($input[$name] ?? null) === null && !isset($nullable[$name])) {
                $input[$name] = $default;
            }
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input Keyed by API parameter name.
     */
    private function dispatch(array $input): SymfonyResponse
    {
        $path = $this->substitutedPath($input);

        $files = [];
        if ($this->fileParams() !== []) {
            $missing = $this->missingProject($input);
            if ($missing !== null) {
                return $missing;
            }
            [$input, $files] = UploadArguments::resolve($input, $this->fileParams());
        }

        $sub = $this->subRequest($path, $input, $files);
        $this->markAsToolCall($sub);

        return $this->dispatchAsTheRequest($sub, $files);
    }

    /**
     * The API's 404 for a project path that names no project, or null, asked before an upload is resolved, which may
     * download a URL. A token that may not reach the name gets the API's own refusal instead, which does not tell it
     * whether the project exists.
     *
     * @param  array<string, mixed>  $input
     */
    private function missingProject(array $input): ?JsonResponse
    {
        $username = $input['username'] ?? null;
        if (! in_array('username', $this->pathParams(), true) || ! is_string($username)
            || ! TokenAbilities::forCurrentRequest()->mayReachProject($username)
            || User::findByUsername($username) !== null) {
            return null;
        }

        return new JsonResponse(['message' => 'Project not found'], 404);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function substitutedPath(array $input): string
    {
        $path = $this->path();

        foreach ($this->pathParams() as $name) {
            $path = str_replace(
                '{' . $name . '}',
                rawurlencode((string)($input[$name] ?? '')),
                $path
            );
        }

        return $path;
    }

    /**
     * A multipart endpoint gets its fields as form parameters and the files in the
     * files bag, as a browser sends them; everything else is a JSON body, whose bag is
     * the `request` bag too, as Request::createFromBase() makes it for a real one, so
     * the input middleware clean what both `input()` and `get()` read.
     * REMOTE_ADDR is the caller's, not 127.0.0.1: the firewall checks a deny against it.
     * The scheme and host are the ones the MCP call came in on, so the links and
     * `meta.path` an endpoint answers with are the ones REST gives, not http://localhost.
     * Blanks and whitespace reach the endpoint as REST gives them, so its rules do not skip them.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $files
     */
    private function subRequest(string $path, array $input, array $files): HttpRequest
    {
        $query = $this->only($input, $this->queryParams());
        $body = $this->only($input, $this->bodyParams());

        $uri = (request()?->getSchemeAndHttpHost() ?? '') . '/api' . $path;
        if ($query !== []) {
            $uri .= '?' . http_build_query($query);
        }

        $sub = $this->createRequest($uri, $body, $files);

        if ($files === [] && $body !== []) {
            $sub->request->replace($body);
            $sub->setJson($sub->request);
        }

        return BlankArguments::inRequest($sub);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $files
     */
    private function createRequest(string $uri, array $body, array $files): HttpRequest
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => request()?->ip() ?? '127.0.0.1'];

        if ($files !== []) {
            return HttpRequest::create($uri, $this->method(), $body, [], $files, $server);
        }

        return HttpRequest::create(
            $uri,
            $this->method(),
            [],
            [],
            [],
            $server + ['CONTENT_TYPE' => 'application/json'],
            // Never null: a request with no content of its own reads php://input, which is the
            // MCP call's JSON-RPC envelope, and the endpoint would judge that as its body.
            $body === [] ? '' : (string) json_encode($body)
        );
    }

    /**
     * Forwards the MCP caller's credentials, so the API re-authorises. The via header
     * is attribution anyone can set; the attribute is server-side and never filled from
     * an inbound request, which is how `EnsureTokenMayUseApi` tells a tool call from a
     * curl with an assistant's token.
     */
    private function markAsToolCall(HttpRequest $sub): void
    {
        $bearer = request()?->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            $sub->headers->set('Authorization', 'Bearer ' . $bearer);
        }

        $sub->headers->set(self::VIA_HEADER, self::VIA_MCP);
        $sub->attributes->set(self::VIA_ATTRIBUTE, true);
    }

    /**
     * Controllers reach for request() as often as the injected instance, so the binding points at the
     * sub-request for the duration and is put back afterwards. Whatever upload the endpoint left behind (a
     * rejected file, a failed call) is removed.
     *
     * A path no route takes (an argument outside the route's own constraint, `constant: "a-b"`) is answered as
     * REST answers it, not with the router's raw "method is not supported" message.
     *
     * @param array<string, mixed> $files
     */
    private function dispatchAsTheRequest(HttpRequest $sub, array $files): SymfonyResponse
    {
        $container = app();
        $original = $container->bound('request') ? $container->make('request') : null;
        $container->instance('request', $sub);

        try {
            return $container->make(Router::class)->dispatch($sub);
        } catch (HttpExceptionInterface $e) {
            return $container->make(ExceptionHandler::class)->render($sub, $e);
        } finally {
            if ($original !== null) {
                $container->instance('request', $original);
            }
            UploadArguments::discard($files);
        }
    }

    /**
     * A null is dropped like an omitted argument, unless the schema admits null
     * for that argument: there the API gives null a meaning of its own.
     *
     * @param array<string, mixed> $input
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    private function only(array $input, array $keys): array
    {
        $nullable = array_flip($this->nullableParams());

        return array_filter(
            array_intersect_key($input, array_flip($keys)),
            fn (mixed $v, int|string $k): bool => $v !== null || isset($nullable[$k]),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * API names of the parameters whose schema admits null.
     *
     * @return array<int, string>
     */
    private function nullableParams(): array
    {
        $renamed = $this->argumentNames();
        $names = [];
        foreach ($this->schemaProperties() as $argument => $definition) {
            if (in_array('null', (array)($definition['type'] ?? []), true)) {
                $names[] = $renamed[$argument] ?? $argument;
            }
        }

        return $names;
    }

    /**
     * The properties the tool's schema gives the model, under the argument names it takes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function schemaProperties(): array
    {
        return (array)(JsonSchemaFactory::object($this->schema(...))->toArray()['properties'] ?? []);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    /** One {@see DownloadWindow} of a downloaded file. */
    private function fileResult(BinaryFileResponse $response, int $offset, int $length): Response
    {
        $file = $response->getFile();

        $window = self::readWindow($file->getPathname(), $offset, $length);
        if ($window === null) {
            return Response::error("Could not read {$file->getFilename()}.");
        }

        $size = @filesize($file->getPathname());

        return Response::json([
            'status' => $response->getStatusCode(),
            'data' => [
                'filename' => $file->getFilename(),
                'mime_type' => self::mimeTypeOf($response, $file),
                'size' => $size === false ? null : $size,
            ] + $window,
        ]);
    }

    /**
     * Read through the stream, since the path may be rootfile://.
     *
     * @return ?array<string, mixed>
     */
    private static function readWindow(string $path, int $offset, int $length): ?array
    {
        $handle = @fopen($path, 'rb');
        $window = $handle === false ? null : DownloadWindow::read($handle, max(0, $offset), $length);
        if ($handle !== false) {
            fclose($handle);
        }

        return $window;
    }

    /** Content sniffing cannot see through rootfile://, so an unspecific type falls back to the extension. */
    private static function mimeTypeOf(BinaryFileResponse $response, \SplFileInfo $file): string
    {
        $mimeType = explode(';', (string)$response->headers->get('Content-Type'))[0];
        if ($mimeType === '' || $mimeType === 'application/octet-stream') {
            $mimeType = MimeTypes::getDefault()->getMimeTypes($file->getExtension())[0] ?? 'application/octet-stream';
        }

        return $mimeType;
    }

    private function decode(SymfonyResponse $response): mixed
    {
        $content = $response->getContent();

        if (!is_string($content) || $content === '') {
            return null;
        }

        $decoded = json_decode($content);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $content;
    }
}
