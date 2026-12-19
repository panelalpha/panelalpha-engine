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
 * Two staging copies of different projects sent at once with one domain or `new_username`: both pass the checks, and
 * the second insert hit users.domain or users.username. Only `project_has_staging` was mapped, so the loser got a bare
 * 500. It gets the 422 a clone gets for the same race.
 */
class ParallelStagingNameRaceTest extends TestCase
{
    use InMemoryDatabase;

    private User $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->source = $this->makeUser('shopsrc', ['template' => 'dind', 'mysql_prefix' => 'shopsrc_'], 'shop.example.test');
        $this->makeMainDomain($this->source, 'shop.example.test');
        $this->makeUser('othersrc', ['template' => 'dind', 'mysql_prefix' => 'othersrc_'], 'other.example.test');
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_staging_copy_whose_domain_another_staging_took_meanwhile_answers_domain_taken(): void
    {
        $this->rivalSavedFirst('rival2', 'race.test');

        $response = $this->postJson('/api/projects/shopsrc/staging', ['new_username' => 'rival1', 'domain' => 'race.test']);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'domain');
        $response->assertJsonPath('problems.0.code', 'domain_taken');
        $this->assertNothingMade('rival1');
    }

    public function test_a_staging_copy_whose_name_another_staging_took_meanwhile_answers_name_taken(): void
    {
        $this->rivalSavedFirst('rival1', 'race2.test');

        $response = $this->postJson('/api/projects/shopsrc/staging', ['new_username' => 'rival1', 'domain' => 'race.test']);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'new_username');
        $response->assertJsonPath('problems.0.code', 'name_taken');
        $this->assertNothingMade(null);
    }

    /** The other project's staging row lands between this request's checks and its insert. */
    private function rivalSavedFirst(string $username, string $domain): void
    {
        $raced = false;
        $sourceId = (int) $this->source->id;
        User::creating(function (User $user) use ($sourceId, $username, $domain, &$raced): void {
            if ($raced || (int) $user->staging !== $sourceId) {
                return;
            }
            $raced = true;
            $rival = User::make(['username' => $username, 'domain' => $domain, 'details' => []]);
            $rival->staging = User::findByUsername('othersrc')?->id;
            $rival->save();
        });
    }

    private function assertNothingMade(?string $username): void
    {
        if ($username !== null) {
            $this->assertNull(User::findByUsername($username));
        }
        $this->assertFalse($this->source->stagingUser()->exists());
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }
}
