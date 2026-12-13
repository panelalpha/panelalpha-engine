<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * Two clones of one source at once both plan `clone.<domain>` (free when each checked it), and the
 * second one's insert hit users.domain's unique index: an uncaught 500. It is the domain refusal instead.
 */
class CloneDomainTakenMeanwhileHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_whose_domain_was_taken_meanwhile_is_refused_on_the_domain(): void
    {
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');
        // The parallel clone's row: saved after this request found `clone.shop.example.test` free on the domains table.
        $this->makeUser('shop1234', [], 'clone.shop.example.test');

        $response = $this->postJson('/api/projects/shop/clone', []);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'domain');
        $response->assertJsonPath('problems.0.code', 'domain_taken');
        $this->assertSame(2, User::query()->count());
    }
}
