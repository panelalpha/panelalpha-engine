<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\Backups\StoredBackupGetTool;
use App\Mcp\Tools\Api\Projects\ProjectCreateTool;
use App\Mcp\Tools\Api\Projects\ProjectGetTool;
use App\Mcp\Tools\Api\Projects\ProjectListTool;
use App\Mcp\Tools\Api\Tasks\TaskGetTool;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An argument is checked against the type the tool's own schema gives it, so a
 * wrong one is refused before anything is dispatched.
 */
class ApiToolArgumentTypesTest extends TestCase
{
    /** @return iterable<string, array{0: class-string, 1: array<string, mixed>, 2: string, 3: string}> */
    public static function wrongTypes(): iterable
    {
        yield 'a string path argument given a list' => [ProjectGetTool::class, ['name' => ['x']], 'name', 'The name must be a string.'];
        yield 'a string path argument given a number' => [ProjectGetTool::class, ['name' => 123], 'name', 'The name must be a string.'];
        yield 'an integer path argument given a list' => [TaskGetTool::class, ['id' => [7]], 'id', 'The id must be an integer.'];
        yield 'an integer path argument given text' => [TaskGetTool::class, ['id' => 'seven'], 'id', 'The id must be an integer.'];
        // Laravel's `integer` alone reads true as 1, which fetched task 1.
        yield 'an integer path argument given true' => [TaskGetTool::class, ['id' => true], 'id', 'The id must be an integer.'];
        yield 'an integer path argument given false' => [TaskGetTool::class, ['id' => false], 'id', 'The id must be an integer.'];
        yield 'an object body argument given text' => [ProjectCreateTool::class, ['name' => 'shop', 'source' => 'https://github.com/acme/shop'], 'source', 'The source must be an array.'];
    }

    /**
     * @param  class-string  $class
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('wrongTypes')]
    public function test_a_wrong_typed_argument_is_a_validation_error(string $class, array $arguments, string $field, string $message): void
    {
        $response = (new $class)->handle(new Request($arguments));

        $this->assertTrue($response->isError(), "{$class} accepted an argument of the wrong type");
        $body = json_decode((string) $response->content(), true);
        $this->assertSame(422, $body['status']);
        $this->assertSame([$message], $body['data']['errors'][$field]);
        $this->assertSame($field, $body['data']['problems'][0]['field']);
    }

    /** The envelope an API 422 comes in, with a code a client can act on. */
    public function test_a_wrong_typed_argument_carries_its_problem_code(): void
    {
        $response = (new TaskGetTool)->handle(new Request(['id' => 'seven']));

        $body = json_decode((string) $response->content(), true);
        $this->assertSame('The id must be an integer.', $body['data']['message']);
        $this->assertSame('id_integer', $body['data']['problems'][0]['code']);
    }

    public function test_true_for_an_integer_query_argument_is_refused_with_its_code(): void
    {
        $response = (new ProjectListTool)->handle(new Request(['per_page' => true]));

        $this->assertTrue($response->isError(), 'per_page: true was read as 1');
        $body = json_decode((string) $response->content(), true);
        $this->assertSame(422, $body['status']);
        $this->assertSame('per_page', $body['data']['problems'][0]['field']);
        $this->assertSame('per_page_integer', $body['data']['problems'][0]['code']);
    }

    /** An argument the tool does not have is refused, not dropped, and the API's name for one points at the tool's. */
    public function test_an_unknown_argument_is_refused_naming_the_one_to_pass(): void
    {
        $response = (new ProjectGetTool)->handle(new Request(['username' => 'shop']));

        $this->assertTrue($response->isError());
        $body = json_decode((string) $response->content(), true);
        $this->assertSame(422, $body['status']);
        $this->assertSame(
            ['field' => 'username', 'code' => 'unknown_field', 'message' => '`username` is not an argument of this tool. Pass it as `name`.', 'hints' => []],
            $body['data']['problems'][0]
        );
        $this->assertSame('name', $body['data']['problems'][1]['field']);
    }

    /**
     * A path parameter stays required and a body field optional.
     */
    public function test_the_rules_keep_the_presence_they_had(): void
    {
        $this->assertSame('required|string', $this->rules(new ProjectGetTool)['name']);
        $this->assertSame('sometimes|nullable|array', $this->rules(new ProjectCreateTool)['source']);
    }

    /** stored_backup_list gives `backup` as a number, which stored_backup_get refused as not a string. */
    public function test_a_stored_backup_is_read_by_the_id_its_list_gives(): void
    {
        $rules = $this->rules(new StoredBackupGetTool);

        $this->assertTrue(Validator::make(['container' => '1', 'project' => 'shop', 'backup' => 12], $rules)->passes());
        $this->assertTrue(Validator::make(['container' => '1', 'project' => 'shop', 'backup' => '12'], $rules)->passes());
    }

    /** A null is still an omitted argument, and still refused where a value is required. */
    public function test_a_null_is_still_an_omitted_argument(): void
    {
        $rules = $this->rules(new ProjectCreateTool);

        $this->assertFalse(Validator::make(['name' => 'shop', 'source' => null], $rules)->fails());
        $this->assertSame(
            'The name field is required.',
            Validator::make(['name' => null], $this->rules(new ProjectGetTool))->errors()->first('name')
        );
    }

    /** @return array<string, string> */
    private function rules(object $tool): array
    {
        $method = new \ReflectionMethod($tool, 'rules');

        return $method->invoke($tool);
    }
}
