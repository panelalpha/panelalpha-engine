<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Http\Requests\ProjectSettingUpdateRequest;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * PUT /projects/{username}/settings/{key}: a value over the cap is refused short, and a refused value is quoted cut,
 * so the refusal does not repeat it in `message`, `errors` and `problems`.
 */
class ProjectSettingValueSizeHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->makeUser('shop', ['template' => 'dind']);
    }

    public function test_a_value_over_the_cap_is_refused_without_echoing_it(): void
    {
        // The report's body: a relative value the setting refuses, so before the cap the refusal quoted it three times.
        $value = str_repeat('a', 1_000_000);

        $response = $this->putJson('/api/projects/shop/settings/persist-paths', ['value' => $value]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['value']);
        $this->assertLessThan(2000, strlen((string) $response->getContent()), 'the refusal must not carry the value');
        $this->assertSame([], User::findByUsername('shop')->getPersistPaths());
    }

    public function test_a_refused_value_under_the_cap_is_quoted_cut(): void
    {
        $value = 'relative/'.str_repeat('b', ProjectSettingUpdateRequest::MAX_VALUE - 100);

        $response = $this->putJson('/api/projects/shop/settings/persist-paths', ['value' => $value]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['value']);
        $this->assertLessThan(3000, strlen((string) $response->getContent()), 'the message quotes the value cut');
        $this->assertStringContainsString('…', (string) $response->json('errors.value.0'));
    }

    public function test_a_valid_value_still_reaches_the_setting(): void
    {
        $value = '/app/storage,/'.str_repeat('c', 200);

        $response = $this->putJson('/api/projects/shop/settings/persist-paths', ['value' => $value]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertContains('/app/storage', User::findByUsername('shop')->getPersistPaths());
    }
}
