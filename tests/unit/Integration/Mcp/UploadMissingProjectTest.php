<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\Files\FileUploadTool;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** An upload for a project that is not there is answered with the API's 404 before its file_url is fetched. */
class UploadMissingProjectTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Http::fake();
    }

    public function test_a_missing_project_is_answered_before_anything_is_downloaded(): void
    {
        $before = glob(sys_get_temp_dir().'/pa-mcp-upload-*') ?: [];

        $response = (new FileUploadTool)->handle(new Request([
            'name' => 'nosuch',
            'path' => '/x',
            'file_url' => 'https://example.com/x.zip',
        ]));

        $this->assertTrue($response->isError());
        $body = json_decode((string) $response->content(), true);
        $this->assertSame(404, $body['status'] ?? null, (string) $response->content());
        $this->assertSame('Project not found', $body['data']['message'] ?? null);
        Http::assertNothingSent();
        $this->assertSame($before, glob(sys_get_temp_dir().'/pa-mcp-upload-*') ?: []);
    }
}
