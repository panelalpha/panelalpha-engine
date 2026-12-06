<?php

namespace Tests\Integration\Mcp;

use App\Mcp\ToolPolicy;
use App\Mcp\Tools\Api\ApiTool;
use App\Mcp\Tools\Api\Backups\BackupDeleteTool;
use App\Mcp\Tools\Api\Backups\BackupRestoreTool;
use App\Mcp\Tools\Api\CDN\CdnPurgeTool;
use App\Mcp\Tools\Api\Domains\DomainDeleteTool;
use App\Mcp\Tools\Api\Files\FileDeleteTool;
use App\Mcp\Tools\Api\Projects\ProjectDeleteTool;
use App\Mcp\Tools\Api\Projects\ProjectGetTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\JsonSchema\JsonSchema as JsonSchemaFactory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Request;
use Tests\TestCase;

/**
 * `project_delete {"name": "x"}` deleted the project at once. The
 * `IsDestructive` annotation and the server's instructions only ask an
 * assistant to check with the operator; nothing enforced it. Every DELETE tool,
 * and cdn_purge, now takes a required `confirm` and refuses a call without
 * `confirm: true` with 422 `confirm_required` before the endpoint runs. The
 * REST API does not change: the panel calls it and asks its own user.
 */
class DestructiveToolConfirmTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $hits = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->hits = [];
        Route::delete('/api/test-mcp/confirm-echo/{id}', function (HttpRequest $r, string $id) {
            $this->hits[] = ['id' => $id, 'query' => $r->query(), 'body' => $r->json()->all()];

            return response()->json(['deleted' => $id]);
        });
    }

    public function test_every_delete_and_the_listed_operations_need_confirm(): void
    {
        $this->assertTrue(ToolPolicy::requiresConfirmation('DELETE', '/anything'));
        $this->assertTrue(ToolPolicy::requiresConfirmation('delete', '/anything'));
        $this->assertTrue(ToolPolicy::requiresConfirmation('POST', '/projects/{username}/domains/{domain}/cdn/purge'));
        $this->assertFalse(ToolPolicy::requiresConfirmation('POST', '/projects'));
        $this->assertFalse(ToolPolicy::requiresConfirmation('GET', '/projects/{username}'));

        foreach ([ProjectDeleteTool::class, DomainDeleteTool::class, BackupDeleteTool::class, FileDeleteTool::class, CdnPurgeTool::class] as $class) {
            $this->assertTrue((new $class)->requiresConfirmation(), $class);
        }
        $this->assertFalse((new ProjectGetTool)->requiresConfirmation());
        // backup_restore keeps the API's own confirm (BackupRestoreRequest), which already refuses.
        $this->assertFalse((new BackupRestoreTool)->requiresConfirmation());
    }

    public function test_every_generated_tool_that_needs_confirm_requires_a_boolean_confirm(): void
    {
        $gated = [];
        $wrong = [];
        foreach (require app_path('Mcp/Tools/Api/generated-tools.php') as $class) {
            /** @var ApiTool $tool */
            $tool = new $class;
            $schema = JsonSchemaFactory::object($tool->schema(...))->toArray();
            $confirm = $schema['properties'][ToolPolicy::CONFIRM_ARGUMENT] ?? null;
            $required = in_array(ToolPolicy::CONFIRM_ARGUMENT, (array) ($schema['required'] ?? []), true);

            if ($tool->requiresConfirmation()) {
                $gated[] = $tool->name();
                if (($confirm['type'] ?? null) !== 'boolean' || ! $required) {
                    $wrong[] = $tool->name();
                }
            }
        }

        $this->assertSame([], $wrong, 'Regenerate: php artisan l5-swagger:generate && php artisan mcp:tool:generate');
        $this->assertContains('project_delete', $gated);
        $this->assertContains('cdn_purge', $gated);
        $this->assertCount(46, $gated, '45 DELETE operations and cdn_purge; update the count when the API changes.');
    }

    public function test_a_call_without_confirm_true_is_refused_and_never_reaches_the_api(): void
    {
        foreach ([
            'omitted' => [],
            'false' => ['confirm' => false],
            'the string true' => ['confirm' => 'true'],
            'one' => ['confirm' => 1],
            'null' => ['confirm' => null],
        ] as $label => $extra) {
            $response = $this->echoTool()->handle(new Request(['id' => '7'] + $extra));

            $this->assertTrue($response->isError(), $label);
            $body = json_decode((string) $response->content(), true);
            $this->assertSame(422, $body['status'] ?? null, $label);
            $this->assertSame('confirm_required', $body['data']['problems'][0]['code'] ?? null, $label);
            $this->assertSame('confirm', $body['data']['problems'][0]['field'] ?? null, $label);
            $this->assertArrayHasKey('confirm', $body['data']['errors'] ?? [], $label);
            $this->assertStringContainsString('confirm: true', (string) ($body['data']['message'] ?? ''), $label);
        }

        $this->assertSame([], $this->hits, 'an unconfirmed call reached the endpoint');
    }

    public function test_the_refusal_comes_before_any_other_argument_check(): void
    {
        $response = $this->echoTool()->handle(new Request([]));

        $body = json_decode((string) $response->content(), true);
        $this->assertSame(['confirm_required'], array_column($body['data']['problems'] ?? [], 'code'));
    }

    public function test_a_confirmed_call_runs_and_confirm_is_not_forwarded(): void
    {
        $response = $this->echoTool()->handle(new Request(['id' => '7', 'confirm' => true]));

        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame([['id' => '7', 'query' => [], 'body' => []]], $this->hits);
    }

    public function test_the_project_delete_tool_refuses_without_confirm(): void
    {
        $response = (new ProjectDeleteTool)->handle(new Request(['name' => 'shop']));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('confirm_required', (string) $response->content());
    }

    public function test_the_generator_gives_a_delete_a_required_confirm_and_keeps_an_api_confirm(): void
    {
        $dir = 'storage/framework/testing/mcp-confirm-'.bin2hex(random_bytes(4));
        File::makeDirectory(base_path($dir.'/out'), 0755, true);
        try {
            file_put_contents(base_path($dir.'/spec.json'), json_encode(['paths' => [
                '/things/{id}' => [
                    'delete' => [
                        'summary' => 'Delete a thing',
                        'tags' => ['Things'],
                        'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    ],
                    'post' => [
                        'summary' => 'Poke a thing',
                        'tags' => ['Things'],
                        'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    ],
                ],
                '/gadgets/{id}' => ['delete' => [
                    'summary' => 'Delete a gadget',
                    'tags' => ['Things'],
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'confirm', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'The API\'s own.'],
                    ],
                ]],
            ]]));
            file_put_contents(base_path($dir.'/names.php'), "<?php return ['DELETE /things/{id}' => 'thing_delete', 'POST /things/{id}' => 'thing_poke', 'DELETE /gadgets/{id}' => 'gadget_delete'];");

            $this->artisan('mcp:tool:generate', [
                '--spec' => $dir.'/spec.json',
                '--out' => $dir.'/out',
                '--names' => $dir.'/names.php',
            ])->assertExitCode(0);

            $delete = (string) file_get_contents(base_path($dir.'/out/Things/ThingDeleteTool.php'));
            $this->assertStringContainsString("'confirm' => \$schema->boolean()->description('Must be true", $delete);
            $this->assertStringContainsString("nothing changes.')->required(),", $delete);
            $this->assertStringNotContainsString('bodyParams', $delete, 'the tool\'s own confirm is not sent to the API');

            $poke = (string) file_get_contents(base_path($dir.'/out/Things/ThingPokeTool.php'));
            $this->assertStringNotContainsString("'confirm'", $poke);

            $gadget = (string) file_get_contents(base_path($dir.'/out/Things/GadgetDeleteTool.php'));
            $this->assertSame(1, substr_count($gadget, "'confirm' => \$schema"), 'one confirm, the API\'s');
            $this->assertStringContainsString("'confirm' => \$schema->boolean()->description('The API\\'s own.')->required(),", $gadget);
            $this->assertMatchesRegularExpression("/queryParams\\(\\): array\\s*\\{\\s*return \\[\\s*'confirm',/", $gadget);
        } finally {
            File::deleteDirectory(base_path($dir));
        }
    }

    private function echoTool(): ApiTool
    {
        return new class extends ApiTool
        {
            protected function method(): string
            {
                return 'DELETE';
            }

            protected function path(): string
            {
                return '/test-mcp/confirm-echo/{id}';
            }

            protected function pathParams(): array
            {
                return ['id'];
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'id' => $schema->string()->required(),
                    'confirm' => $schema->boolean()->required(),
                ];
            }
        };
    }
}
