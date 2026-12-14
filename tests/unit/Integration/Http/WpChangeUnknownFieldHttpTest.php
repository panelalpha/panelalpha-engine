<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A WordPress change that cannot be undone takes only its own fields: another one, a typo of a real one among them,
 * is a 422 that names it before the project is read, never dropped while the change runs without it. A read still
 * takes what it knows.
 */
class WpChangeUnknownFieldHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const BASE = '/api/projects/wp1628-missing/wp';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    /** @return array<string, array{string, string, array<string, mixed>, string}> */
    public static function changes(): array
    {
        return [
            'search-replace without its dry run' => ['POST', self::BASE.'/search-replace', ['search' => 'a', 'replacement' => 'b', 'arg' => ['--dry-run']], 'arg'],
            'search-replace with a dry_run flag' => ['POST', self::BASE.'/search-replace', ['search' => 'a', 'replacement' => 'b', 'dry_run' => true], 'dry_run'],
            'database import into another install' => ['POST', self::BASE.'/database/import', ['file' => 'dump.sql', 'paht' => 'blog'], 'paht'],
            'user delete without its reassign' => ['DELETE', self::BASE.'/users/editor?reasign=admin', [], 'reasign'],
            'plugin delete from another install' => ['DELETE', self::BASE.'/plugins/akismet?paht=blog', [], 'paht'],
            'plugin update in another install' => ['POST', self::BASE.'/plugins/akismet/update', ['paht' => 'blog'], 'paht'],
            'theme delete from another install' => ['DELETE', self::BASE.'/themes/astra?paht=blog', [], 'paht'],
            'config delete from another install' => ['DELETE', self::BASE.'/config/WP_DEBUG?paht=blog', [], 'paht'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('changes')]
    public function test_a_field_the_change_does_not_take_is_a_422_that_names_it(string $method, string $uri, array $body, string $field): void
    {
        $response = $this->json($method, $uri, $body);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame([[$field, 'unknown_field']], $this->problems($response));
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function ownFields(): array
    {
        return [
            'search-replace' => ['POST', self::BASE.'/search-replace', ['search' => 'a', 'replacement' => 'b', 'args' => ['--dry-run'], 'path' => 'blog', 'service' => 'wordpress', 'skip_plugins' => true]],
            'database import' => ['POST', self::BASE.'/database/import', ['file' => 'dump.sql', 'path' => 'blog', 'skip_plugins' => true]],
            'user delete' => ['DELETE', self::BASE.'/users/editor?reassign=admin&path=blog', []],
            'user sso' => ['POST', self::BASE.'/users/editor/sso', ['path' => 'blog']],
            'plugin delete' => ['DELETE', self::BASE.'/plugins/akismet?path=blog&skip_plugins=1', []],
            'theme activate' => ['POST', self::BASE.'/themes/astra/activate', ['path' => 'blog']],
            'config delete' => ['DELETE', self::BASE.'/config/WP_DEBUG?path=blog&type=constant', []],
            'a read with another field' => ['GET', self::BASE.'/plugins/akismet/installed?paht=blog', []],
            'a config read with another field' => ['GET', self::BASE.'/config/WP_DEBUG?_=1', []],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('ownFields')]
    public function test_the_fields_it_takes_pass_on_to_the_project_lookup(string $method, string $uri, array $body): void
    {
        $response = $this->json($method, $uri, $body);

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return list<array{string, string}> */
    private function problems(TestResponse $response): array
    {
        return array_map(
            static fn (array $problem): array => [$problem['field'], $problem['code']],
            $response->json('problems') ?? [],
        );
    }
}
