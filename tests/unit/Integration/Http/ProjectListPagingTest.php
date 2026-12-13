<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A page size the list cannot use is refused, as on /tasks, rather than reaching the query. */
class ProjectListPagingTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeUser('alice');
    }

    #[DataProvider('unusablePageSizeProvider')]
    public function test_a_page_size_below_one_is_refused(string $perPage): void
    {
        $response = $this->getJson("/api/projects?per_page={$perPage}");

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'per_page_min');
    }

    /** @return array<string, array{string}> */
    public static function unusablePageSizeProvider(): array
    {
        return ['negative' => ['-1'], 'very negative' => ['-100'], 'zero' => ['0']];
    }

    /** `/tasks` stops at 200; the project list took any size and read every row into one answer. */
    public function test_a_page_size_above_the_maximum_is_refused(): void
    {
        $response = $this->getJson('/api/projects?per_page=999999');

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'per_page_max');
    }

    public function test_the_largest_page_size_lists_the_projects(): void
    {
        $this->getJson('/api/projects?per_page=200')->assertOk()->assertJsonPath('data.0.username', 'alice');
    }

    /** The page links dropped the query, so `next` of a one-project page went back to pages of 15. */
    public function test_the_page_links_keep_the_page_size(): void
    {
        $this->makeUser('bob');

        $next = (string) $this->getJson('/api/projects?per_page=1')->assertOk()->json('links.next');

        $this->assertStringContainsString('per_page=1', $next);
    }

    public function test_a_positive_page_size_lists_the_projects(): void
    {
        $this->getJson('/api/projects?per_page=1')->assertOk()->assertJsonPath('data.0.username', 'alice');
    }
}
