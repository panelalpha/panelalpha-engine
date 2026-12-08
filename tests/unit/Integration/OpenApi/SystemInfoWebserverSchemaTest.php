<?php

namespace Tests\Integration\OpenApi;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * GET /system/info and GET /system/webserver describe the request flow (proxy server, PHP webserver, PHP) and the
 * proxy server's fields, its version a string or null, read back from a generation.
 */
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

    public function test_the_request_flow_and_the_proxy_server_version(): void
    {
        config(['l5-swagger.defaults.paths.docs' => base_path($this->dir.'/spec')]);
        $this->assertSame(0, Artisan::call('l5-swagger:generate'));

        $spec = json_decode(File::get(base_path($this->dir.'/spec/api-docs.json')), true);
        $schemas = $spec['components']['schemas'];
        $webserver = $schemas['WebserverDetails']['properties'];

        $this->assertSame(
            ['proxy_server', 'proxy_server_choices', 'edge_mode', 'php_webserver', 'php', 'servers', 'name', 'version', 'slug', 'metadata'],
            array_keys($webserver)
        );
        $this->assertSame(
            ['nginx-proxy', 'apache', 'nginx', 'litespeed', 'openlitespeed'],
            $webserver['proxy_server']['enum']
        );
        $this->assertSame('boolean', $webserver['edge_mode']['type']);
        $this->assertSame(['account', 'apache', 'nginx', 'litespeed', 'openlitespeed'], $webserver['php_webserver']['enum']);
        $this->assertSame(['php-fpm', 'lsphp'], $webserver['php']['properties']['runtime']['enum']);
        $server = $webserver['servers']['items']['properties'];
        $this->assertSame(['front', 'edge', 'internal_proxy', 'php_webserver'], $server['role']['enum']);
        $this->assertSame(['sites-http', 'sites-proxy', 'sites-backend'], $server['service']['enum']);
        $this->assertTrue($server['version']['nullable']);
        $this->assertSame(['port', 'address', 'purpose'], array_keys($server['ports']['items']['properties']));
        $this->assertSame('string', $webserver['version']['type']);
        $this->assertTrue($webserver['version']['nullable']);
        // The value is a map of LiteSpeed's facts, empty most of the time: an object, never `[]`.
        $this->assertSame('object', $webserver['metadata']['type']);

        $this->assertSame('#/components/schemas/WebserverDetails', $schemas['SystemInfo']['properties']['webserver']['allOf'][0]['$ref']);
        $this->assertSame(
            '#/components/schemas/WebserverDetails',
            $spec['paths']['/system/webserver']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref'],
        );
        $this->assertTrue($spec['paths']['/system/change-webserver']['put']['deprecated']);
        $this->assertArrayNotHasKey('deprecated', $spec['paths']['/system/php-webserver']['put']);
    }
}
