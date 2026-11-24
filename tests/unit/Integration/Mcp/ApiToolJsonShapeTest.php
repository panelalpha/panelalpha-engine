<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\ApiTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Request;
use Tests\TestCase;

/**
 * A tool relays the API's JSON as it is: an empty object stays `{}` and an
 * empty array stays `[]`.
 */
class ApiToolJsonShapeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::post('/api/test-mcp/shape', fn (HttpRequest $r) => response()->json([
            'build_args' => new \stdClass,
            'files' => [],
            'nested' => ['inner' => new \stdClass, 'list' => []],
        ]));
        Route::post('/api/test-mcp/refused', fn (HttpRequest $r) => response()->json([
            'message' => 'The given data was invalid.',
            'errors' => ['username' => ['The username has already been taken.']],
            'problems' => [['field' => 'username', 'code' => 'username_invalid']],
        ], 422));
        Route::post('/api/test-mcp/worded', fn (HttpRequest $r) => response()->json([
            'message' => 'username is required when owner_scope is user (and 1 more error)',
            'errors' => [
                'username' => ['username is required when owner_scope is user'],
                'admin_username' => ['The admin username field is required.'],
                'owner_scope' => ['The owner scope names no username here.'],
                'login' => ['The `login` field is required.'],
            ],
            'problems' => [
                ['field' => 'username', 'code' => 'username_invalid', 'message' => 'username is required when owner_scope is user'],
                ['field' => 'admin_username', 'code' => 'admin_username_required', 'message' => 'The admin username field is required.'],
            ],
        ], 422));
    }

    public function test_an_empty_object_is_not_re_encoded_as_an_array(): void
    {
        $body = (string) $this->tool('/test-mcp/shape')->handle(new Request([]))->content();

        $this->assertStringContainsString('"build_args":{}', $body);
        $this->assertStringContainsString('"files":[]', $body);
        $this->assertStringContainsString('"inner":{}', $body);
        $this->assertStringContainsString('"list":[]', $body);
    }

    public function test_an_error_body_still_names_fields_as_the_tool_does(): void
    {
        $body = (string) $this->tool('/test-mcp/refused')->handle(new Request([]))->content();

        $this->assertStringContainsString('"name"', $body);
        $this->assertStringContainsString('"field":"name"', $body);
        $this->assertStringContainsString('"code":"name_invalid"', $body);
    }

    public function test_the_messages_of_a_renamed_field_name_it_as_the_tool_does(): void
    {
        $body = json_decode((string) $this->tool('/test-mcp/worded')->handle(new Request([]))->content(), true)['data'];

        $this->assertSame('name is required when owner_scope is user (and 1 more error)', $body['message']);
        $this->assertSame(['name is required when owner_scope is user'], $body['errors']['name']);
        $this->assertSame(['The admin login field is required.'], $body['errors']['admin_login']);
        $this->assertSame(['The owner scope names no username here.'], $body['errors']['owner_scope']);
        $this->assertSame(['The `admin_user` field is required.'], $body['errors']['admin_user']);
        $this->assertSame('name is required when owner_scope is user', $body['problems'][0]['message']);
        $this->assertSame('The admin login field is required.', $body['problems'][1]['message']);
    }

    private function tool(string $path): ApiTool
    {
        return new class($path) extends ApiTool
        {
            public function __construct(private string $apiPath) {}

            protected function method(): string
            {
                return 'POST';
            }

            protected function path(): string
            {
                return $this->apiPath;
            }

            protected function argumentNames(): array
            {
                return ['name' => 'username', 'admin_login' => 'admin_username', 'admin_user' => 'login'];
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }
        };
    }
}
