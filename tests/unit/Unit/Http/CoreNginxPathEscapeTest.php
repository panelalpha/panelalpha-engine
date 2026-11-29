<?php

namespace Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * nginx decodes a path and resolves its dot segments before it routes or
 * proxies it, so /api/projects/alice/x/..%2F..%2Fbob reached the API as
 * /api/projects/bob. The raw path is refused instead.
 */
class CoreNginxPathEscapeTest extends TestCase
{
    private function config(): string
    {
        $path = __DIR__.'/../../../../config/core/nginx.conf';
        if (! is_file($path)) {
            $this->markTestSkipped('config/core/nginx.conf is not beside core/ here');
        }

        return (string) file_get_contents($path);
    }

    private function refuses(string $requestUri): bool
    {
        preg_match('/map \$request_uri \$pa_path_escapes \{.*?"~\*(.+?)" 1;/s', $this->config(), $match);
        $this->assertNotEmpty($match, 'the map that names an escaping path');

        return preg_match('~'.$match[1].'~i', $requestUri) === 1;
    }

    /** @return array<string, array{string}> */
    public static function escapes(): array
    {
        return [
            'encoded slashes' => ['/api/projects/alice/settings/..%2F..%2Fbob'],
            'lower-case encoded slashes' => ['/api/projects/alice/wp/options/..%2f..%2f..%2fbob'],
            'encoded dots and slashes' => ['/api/projects/alice/settings/%2E%2E%2F%2E%2E%2Fbob'],
            'encoded dots' => ['/api/projects/alice/%2e%2e/bob'],
            'a raw parent segment' => ['/api/projects/alice/../bob'],
            'a raw current segment' => ['/api/projects/alice/./../bob'],
            'doubled slashes around a parent' => ['/api/projects/alice//..//bob'],
            'a parent segment last' => ['/api/projects/alice/..'],
            'a parent segment before the query' => ['/api/projects/alice/..?x=1'],
            'an encoded backslash' => ['/api/projects/alice/settings/..%5c..%5cbob'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function plainPaths(): array
    {
        return [
            'a project' => ['/api/projects/alice'],
            'a domain' => ['/api/projects/alice/domains/shop.example.com'],
            'a dotted log file' => ['/api/projects/alice/domains/shop.example.com/log-files/error.log'],
            'a plugin slug' => ['/api/projects/alice/wp/plugins/akismet'],
            'a hidden name' => ['/api/projects/alice/settings/.env'],
            'dots inside a name' => ['/api/projects/alice/settings/a..b'],
            'dots in the query only' => ['/api/projects/alice/files?path=../x%2Fy'],
            'a double-encoded value' => ['/api/projects/alice/settings/%252e%252e%252fbob'],
        ];
    }

    #[DataProvider('escapes')]
    public function test_a_path_that_could_leave_its_project_is_refused(string $requestUri): void
    {
        $this->assertTrue($this->refuses($requestUri));
    }

    #[DataProvider('plainPaths')]
    public function test_a_path_that_names_one_place_goes_through(string $requestUri): void
    {
        $this->assertFalse($this->refuses($requestUri));
    }

    public function test_both_servers_refuse_it_before_any_location(): void
    {
        $conf = $this->config();

        $this->assertSame(2, substr_count($conf, "if (\$pa_path_escapes) {\n            rewrite ^ /pa-path-refused last;"));
        $this->assertSame(2, substr_count($conf, "location = /pa-path-refused {\n            internal;"));
    }

    public function test_the_api_port_hands_the_path_on_as_the_client_sent_it(): void
    {
        $api = substr($this->config(), (int) strpos($this->config(), 'listen 2011 ssl;'));

        $this->assertStringContainsString('proxy_pass http://'.TestNetwork::LOOPBACK.';', $api);
        $this->assertStringNotContainsString('proxy_pass http://'.TestNetwork::LOOPBACK.'/;', $api);
    }
}
