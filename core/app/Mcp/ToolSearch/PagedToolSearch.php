<?php

namespace App\Mcp\ToolSearch;

use App\Auth\ReloadedToken;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch;

/**
 * laravel/mcp's catalogue with an `offset` on search_tools, so a result with
 * `hasMore` can be followed past the first page, and an execute_tools whose
 * refusals name the member at fault and whose answer names the calls it did
 * not run after a failing one.
 */
class PagedToolSearch extends ToolSearch
{
    /** @return array{PagedSearchTools, CatalogueExecuteTools} */
    public function tools(): array
    {
        return [new PagedSearchTools($this), new CatalogueExecuteTools($this, $this->maxToolCalls)];
    }

    /**
     * The first word of every tool name in the catalogue, so an agent knows
     * which areas exist before it has to guess a search word.
     *
     * @return list<string>
     */
    public function areas(): array
    {
        return $this->resolvedTools()
            ->map(fn (Tool $tool): string => explode('_', $tool->name(), 2)[0])
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /** One line naming the areas, for the server instructions and search_tools. */
    public function areasLine(): string
    {
        return 'Tool names in the catalogue begin with: '.implode(', ', $this->areas()).'.';
    }

    /** @return array<string, mixed> */
    public function searchPage(string $query, int $limit, int $offset): array
    {
        // Rank everything with the package's own scoring, then page it under
        // the same output budget the package applies to one page.
        $budget = $this->maxOutputBytes;
        $this->maxOutputBytes = PHP_INT_MAX;
        try {
            $ranked = parent::search($query, PHP_INT_MAX)['tools'];
        } finally {
            $this->maxOutputBytes = $budget;
        }

        $page = array_slice($ranked, $offset, $limit);
        $tools = [];
        $size = $this->outputSize(['ok' => true, 'tools' => [], 'hasMore' => false, 'nextOffset' => PHP_INT_MAX]);

        foreach ($page as $tool) {
            $size += $this->outputSize($tool) + 1;

            if ($size > $this->maxOutputBytes) {
                if ($tools === []) {
                    return $this->outputLimitExceeded();
                }

                break;
            }

            $tools[] = $tool;
        }

        $next = $offset + count($tools);
        $hasMore = $next < count($ranked);

        return ['ok' => true, 'tools' => $tools, 'hasMore' => $hasMore, ...$hasMore ? ['nextOffset' => $next] : []];
    }

    /**
     * The package's execute_tools, which still stops at the first failing call
     * (a later call may depend on it), but says so: the answer listed only the
     * calls up to the failure, so a client could not tell the calls after it
     * from calls that were never sent. `not_run` names each of
     * them by its index in `calls`; the calls before the failure were applied.
     *
     * @param  array<int, array{name: string, arguments?: array<string, mixed>}>  $calls
     * @return array<int, Response>
     */
    public function execute(array $calls, Request $parentRequest): array
    {
        $calls = array_values($calls);
        $results = [];
        $responses = [];
        $tools = $this->resolvedTools();
        $size = $this->outputSize(['ok' => true, 'results' => []]);

        foreach ($calls as $index => $call) {
            $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            $invocation = $this->invokeTool($tools, $call['name'], $arguments, $parentRequest, $index);
            $result = $invocation['result'];
            CatalogueCallLog::current()?->ran($call['name'], $arguments, $result);
            array_push($responses, ...$invocation['notifications']);
            $results[] = $entry = ['name' => $call['name'], ...$result];
            $size += $this->outputSize($entry) + 1;

            if ($size > $this->maxOutputBytes) {
                return [...$responses, $this->response($this->outputLimitExceeded(count($results), $index + 1), true)];
            }

            if ($result['isError']) {
                return [...$responses, $this->response(['ok' => false, 'results' => $results, ...self::notRun($calls, $index)], true)];
            }
        }

        return [...$responses, $this->response(['ok' => true, 'results' => $results])];
    }

    /**
     * Every call in a batch runs inside the request whose token was checked once, at its start, so each checks the
     * token again: a revoke, an expiry or a narrowed limit stops the batch at its next call.
     *
     * @param  Collection<int, Tool>  $tools
     * @param  array<string, mixed>  $arguments
     * @return array{notifications: array<int, Response>, result: array<string, mixed>}
     */
    protected function invokeTool(Collection $tools, string $name, array $arguments, Request $parentRequest, int $index): array
    {
        $tool = $tools->first(fn (Tool $tool): bool => $tool->name() === $name);
        $refusal = $tool instanceof Tool ? ReloadedToken::refusal($tool::class, $name) : null;

        if ($refusal !== null) {
            return ['notifications' => [], 'result' => $this->failedResult($refusal)];
        }

        return parent::invokeTool($tools, $name, $arguments, $parentRequest, $index);
    }

    /**
     * @param  list<array{name: string, arguments?: array<string, mixed>}>  $calls
     * @return array{stopped_at: int, message: string, not_run: list<array{index: int, name: string}>}|array{}
     */
    private static function notRun(array $calls, int $failed): array
    {
        $rest = array_slice($calls, $failed + 1, null, true);
        if ($rest === []) {
            return [];
        }

        $notRun = [];
        foreach ($rest as $index => $call) {
            $notRun[] = ['index' => $index, 'name' => $call['name']];
        }

        return [
            'stopped_at' => $failed,
            'message' => 'Call '.$failed.' failed, so the '.count($notRun).' call(s) after it were not run. '
                .'The calls before it were applied.',
            'not_run' => $notRun,
        ];
    }
}
