<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A file or folder name may start or end with a space. The files routes take
 * their paths as sent: trimmed, `x ` became `x`, a different file.
 */
class FilePathVerbatimInputTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function fileRoutes(): array
    {
        return [
            'remove' => ['DELETE', '/api/projects/alice/files/remove'],
            'mv' => ['PUT', '/api/projects/alice/files/mv'],
            'cp, users prefix' => ['PUT', '/api/users/alice/files/cp'],
            'chmod' => ['PUT', '/api/projects/alice/files/chmod'],
            'mkdir' => ['POST', '/api/projects/alice/files/mkdir'],
            'zip' => ['POST', '/api/projects/alice/files/zip'],
            'list' => ['GET', '/api/projects/alice/files/list'],
        ];
    }

    #[DataProvider('fileRoutes')]
    public function test_padded_paths_pass_unchanged(string $method, string $uri): void
    {
        $body = ['path' => 'site/public_html/x ', 'destination' => ' lead.txt', 'name' => ' dir '];

        $this->assertSame($body, $this->throughMiddleware($method, $uri, $body));
    }

    public function test_an_empty_path_is_still_null_for_the_required_rule(): void
    {
        $this->assertSame(['path' => null], $this->throughMiddleware('PUT', '/api/projects/alice/files/chmod', ['path' => '']));
    }

    public function test_other_routes_are_still_trimmed(): void
    {
        $this->assertSame(
            ['domain' => 'example.com'],
            $this->throughMiddleware('POST', '/api/projects/alice/domains', ['domain' => ' example.com ']),
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function throughMiddleware(string $method, string $uri, array $body): array
    {
        $request = Request::create($uri, $method, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($body));

        return (new TrimStrings)->handle(
            $request,
            static fn (Request $trimmed) => (new ConvertEmptyStringsToNull)->handle(
                $trimmed,
                static fn (Request $r) => $r->json()->all(),
            ),
        );
    }
}
