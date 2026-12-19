<?php

namespace Tests\Integration\Mcp;

use App\Http\Requests\MetricsRangeRequest;
use App\Mcp\Tools\Api\ApiTool;
use App\Mcp\Tools\MetricsLatestTool;
use App\Mcp\Tools\ProjectListSummaryTool;
use App\Mcp\ToolSearch\PagedToolSearch;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

/**
 * A `""` or whitespace argument reaches the endpoint as a REST request's would: null, after TrimStrings and
 * ConvertEmptyStringsToNull. Laravel's rules skip a blank instead of refusing it, so as a string it passed `integer`,
 * `array` and `string` and was stored as 0 or as an empty domain.
 */
class ApiToolBlankArgumentsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'mcp_blank_').'.txt';

        $echo = fn (HttpRequest $r) => response()->json([
            'all' => $r->all(),
            'get' => ['domain' => $r->get('domain'), 'aliases' => $r->get('aliases')],
            'query' => $r->query->all(),
        ]);
        Route::put('/api/test-mcp/blank-echo', $echo);
        Route::get('/api/test-mcp/blank-echo', $echo);
        Route::put('/api/projects/mcp-blank/files/blank-echo', $echo);
        Route::get('/api/test-mcp/blank-limit', fn (HttpRequest $r) => response()->json(
            $r->validate(['limit' => ['sometimes', 'integer', 'min:1']])
        ));
        Route::get('/api/test-mcp/blank-range', fn (MetricsRangeRequest $r) => response()->json(['range' => $r->range()]));
        Route::get('/api/test-mcp/blank-download', fn () => response()->download($this->file));
        Route::get('/api/test-mcp/blank-rows', fn () => response()->json(['data' => array_fill(0, 100, str_repeat('a', 5000))]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_a_blank_body_argument_reaches_the_endpoint_as_null(): void
    {
        $data = $this->data($this->tool('PUT', '/test-mcp/blank-echo', body: ['domain', 'aliases', 'disk_space_limit'])
            ->handle(new Request(['domain' => '', 'aliases' => "  \t", 'disk_space_limit' => ''])));

        $this->assertSame(['domain' => null, 'aliases' => null, 'disk_space_limit' => null], $data['all']);
        $this->assertSame(['domain' => null, 'aliases' => null], $data['get']);
    }

    public function test_a_padded_body_argument_is_trimmed_and_a_blank_inside_a_list_is_null(): void
    {
        $data = $this->data($this->tool('PUT', '/test-mcp/blank-echo', body: ['domain', 'aliases'])
            ->handle(new Request(['domain' => ' shop.test ', 'aliases' => ['www.shop.test ', ' ']])));

        $this->assertSame(['domain' => 'shop.test', 'aliases' => ['www.shop.test', null]], $data['all']);
    }

    public function test_a_blank_query_argument_reaches_the_endpoint_as_null(): void
    {
        $data = $this->data($this->tool('GET', '/test-mcp/blank-echo', query: ['limit'])->handle(new Request(['limit' => ''])));

        $this->assertSame(['limit' => null], $data['query']);
    }

    public function test_a_blank_integer_is_refused_by_the_endpoint_as_rest_refuses_it(): void
    {
        $response = $this->tool('GET', '/test-mcp/blank-limit', query: ['limit'])->handle(new Request(['limit' => '']));

        $this->assertTrue($response->isError(), 'limit "" was read as 0');
        $this->assertSame(422, $this->payload($response)['status']);
    }

    public function test_a_blank_metrics_range_is_refused_not_looked_up(): void
    {
        foreach (['', ' ', "\t"] as $range) {
            $response = $this->tool('GET', '/test-mcp/blank-range', query: ['range'])->handle(new Request(['range' => $range]));

            $this->assertTrue($response->isError(), 'range '.json_encode($range).' passed as a range');
            $this->assertSame(422, $this->payload($response)['status']);
        }
    }

    /** A password is checked as sent over REST (TrimStrings' except list), so it is over MCP. */
    public function test_a_field_rest_keeps_untrimmed_is_kept_untrimmed(): void
    {
        $data = $this->data($this->tool('PUT', '/test-mcp/blank-echo', body: ['password'])->handle(new Request(['password' => ' s3cret '])));

        $this->assertSame(['password' => ' s3cret '], $data['all']);
    }

    /** The files routes keep a name's spaces over REST; an empty one is still null there. */
    public function test_a_route_rest_does_not_trim_keeps_the_spaces_but_not_a_blank(): void
    {
        $data = $this->data($this->tool('PUT', '/projects/mcp-blank/files/blank-echo', body: ['path', 'destination'])
            ->handle(new Request(['path' => 'x ', 'destination' => ''])));

        $this->assertSame(['path' => 'x ', 'destination' => null], $data['all']);
    }

    public function test_a_blank_download_window_is_refused_not_read_as_zero(): void
    {
        file_put_contents($this->file, str_repeat('a', 100));

        foreach (['length', 'offset'] as $argument) {
            $response = $this->tool('GET', '/test-mcp/blank-download', file: true)->handle(new Request([$argument => '']));

            $this->assertTrue($response->isError(), "{$argument} \"\" was read as 0");
            $body = $this->payload($response);
            $this->assertSame(422, $body['status']);
            $this->assertSame($argument, $body['data']['problems'][0]['field']);
        }
    }

    public function test_the_suggested_limit_is_sized_from_the_rows_the_page_held(): void
    {
        $message = (string) $this->tool('GET', '/test-mcp/blank-rows', query: ['limit'])->handle(new Request(['limit' => 5000]))->content();

        // 100 rows made 488 KB: half of what fits is 26, where scaling the 5000 asked for gave 1309, over the cap again.
        $this->assertStringContainsString('The result is 488 KB', $message);
        $this->assertStringContainsString('Call again with `limit` 26 or less (this call asked for 5000).', $message);
    }

    public function test_search_tools_reads_a_blank_limit_and_offset_as_omitted(): void
    {
        $search = (new PagedToolSearch([MetricsLatestTool::class, ProjectListSummaryTool::class]))->tools()[0];

        $page = json_decode((string) $search->handle(new Request(['query' => 'metrics project summary latest', 'limit' => '', 'offset' => ' ']))->content(), true);

        $this->assertTrue($page['ok']);
        $this->assertCount(2, $page['tools']);
        $this->assertFalse($page['hasMore']);
    }

    /**
     * @param  list<string>  $body
     * @param  list<string>  $query
     */
    private function tool(string $method, string $path, array $body = [], array $query = [], bool $file = false): ApiTool
    {
        return new class ($method, $path, $body, $query, $file) extends ApiTool
        {
            /**
             * @param  list<string>  $body
             * @param  list<string>  $query
             */
            public function __construct(
                private string $verb,
                private string $apiPath,
                private array $body,
                private array $query,
                private bool $file,
            ) {}

            protected function method(): string
            {
                return $this->verb;
            }

            protected function path(): string
            {
                return $this->apiPath;
            }

            protected function bodyParams(): array
            {
                return $this->body;
            }

            protected function queryParams(): array
            {
                return $this->query;
            }

            protected function returnsFile(): bool
            {
                return $this->file;
            }
        };
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        $this->assertFalse($response->isError(), (string) $response->content());

        return $this->payload($response)['data'];
    }

    /** @return array<string, mixed> */
    private function payload(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }
}
