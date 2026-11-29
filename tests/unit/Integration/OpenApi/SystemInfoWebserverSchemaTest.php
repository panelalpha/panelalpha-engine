<?php

namespace Tests\Integration\OpenApi;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** GET /system/info describes the webserver's fields, its version a string or null, read back from a generation. */
class SystemInfoWebserverSchemaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = 'storage/framework/testing/openapi-'.bin2hex(random_bytes(4));
        File::makeDirectory(base_path($this->dir.'/spec'), 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path($this->dir));
        parent::tearDown();
    }

    public function test_the_webserver_version_is_a_string_or_null(): void
    {
        config(['l5-swagger.defaults.paths.docs' => base_path($this->dir.'/spec')]);
        $this->assertSame(0, Artisan::call('l5-swagger:generate'));

        $schemas = json_decode(File::get(base_path($this->dir.'/spec/api-docs.json')), true)['components']['schemas'];
        $webserver = $schemas['SystemInfo']['properties']['webserver']['properties'];

        $this->assertSame(['name', 'version', 'slug', 'metadata'], array_keys($webserver));
        $this->assertSame('string', $webserver['version']['type']);
        $this->assertTrue($webserver['version']['nullable']);
    }
}
