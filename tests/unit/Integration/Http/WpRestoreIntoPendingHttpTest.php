<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * GET wp/core on a project a restore-into is still making is busy, not 422 `core_invalid` with the root broker's guard
 * text: the project has no account yet.
 */
class WpRestoreIntoPendingHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_wordpress_of_a_project_still_being_restored_into_is_busy(): void
    {
        $user = $this->makeUser('wprestoring', ['template' => 'default', 'async_status' => ['restore' => 'pending']]);
        $user->status = 'pending';
        $user->save();

        $response = $this->getJson("/api/projects/{$user->username}/wp/core");

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('project_busy', $response->json('problems.0.code'));
        $this->assertStringContainsString('being restored from a backup', (string) $response->json('message'));
    }
}
