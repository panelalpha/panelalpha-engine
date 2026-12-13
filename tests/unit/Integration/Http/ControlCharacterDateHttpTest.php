<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A NUL byte in a bandwidth or visitors date reached DateTime::createFromFormat() inside the date rules, which throws on
 * it: the caller got a 500 where any other malformed date is refused with 422 `date_format`. The NUL sits inside the
 * value: TrimStrings strips one at either end before the rules run, as it does a space.
 */
class ControlCharacterDateHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'alice.test'), 'alice.test');
    }

    public function test_a_nul_byte_in_a_date_is_refused_as_a_malformed_date(): void
    {
        $routes = [
            '/api/projects/alice/bandwidth?group_by=day&',
            '/api/projects/alice/domains/alice.test/bandwidth?group_by=day&',
            '/api/projects/alice/domains/alice.test/visitors?',
            '/api/projects/alice/domains/alice.test/visitors/pages?',
        ];
        foreach ($routes as $route) {
            foreach (['start' => 'start=2026-12-%0001&end=2026-12-12', 'end' => 'start=2026-12-01&end=2026-12-%0012'] as $field => $query) {
                $this->getJson($route.$query)
                    ->assertStatus(422)
                    ->assertJsonPath('problems.0.field', $field)
                    ->assertJsonPath('problems.0.code', "{$field}_date_format");
            }
        }
    }
}
