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

    public function test_a_positive_page_size_lists_the_projects(): void
    {
        $this->getJson('/api/projects?per_page=1')->assertOk()->assertJsonPath('data.0.username', 'alice');
    }
}
