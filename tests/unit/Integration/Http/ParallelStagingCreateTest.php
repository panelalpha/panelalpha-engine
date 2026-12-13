<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * Of two "create staging" requests for one project at once (a double click), the loser gets the
 * 422 a create sent after the first one gets, not a 500 from the unique `users.staging`.
 */
class ParallelStagingCreateTest extends TestCase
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

    public function test_a_create_that_loses_the_race_to_another_create_answers_422_not_500(): void
    {
        $source = $this->makeUser('shopsrc', ['template' => 'default'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');

        // The other request's staging row lands between this request's checks and its insert.
        $raced = false;
        User::creating(function (User $user) use ($source, &$raced): void {
            if ($raced || (int) $user->staging !== (int) $source->id) {
                return;
            }
            $raced = true;
            $rival = User::make(['username' => 'shoprival', 'domain' => 'rival.shop.example.test', 'details' => []]);
            $rival->staging = $source->id;
            $rival->save();
        });

        $this->postJson('/api/projects/shopsrc/staging', ['new_username' => 'shopstage', 'domain' => 'staging.shop.example.test'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'project_has_staging');

        $this->assertTrue($raced);
        $this->assertNull(User::findByUsername('shopstage'));
        $this->assertSame('shoprival', $source->stagingUser()->value('username'));
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }
}
