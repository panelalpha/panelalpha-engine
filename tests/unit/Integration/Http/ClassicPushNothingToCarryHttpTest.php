<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\PushState;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** Without its files a PHP hosting project pushes only its MySQL databases, so a source with none carries nothing. */
class ClassicPushNothingToCarryHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    public function test_a_database_only_push_from_a_source_without_databases_is_422_nothing_to_push(): void
    {
        [$from, $to] = $this->classicPair(withDatabase: false);

        $response = $this->postJson("/api/projects/{$from->username}/push", [
            'target' => $to->username,
            'files' => false,
            'databases' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'databases');
        $response->assertJsonPath('problems.0.code', 'nothing_to_push');
        Queue::assertNothingPushed();
    }

    public function test_a_database_only_push_from_a_source_with_a_database_is_accepted(): void
    {
        [$from, $to] = $this->classicPair(withDatabase: true);

        $response = $this->postJson("/api/projects/{$from->username}/push", [
            'target' => $to->username,
            'files' => false,
        ]);

        $response->assertStatus(202);
        Queue::assertPushed(PushState::class, static fn (PushState $job): bool => ! $job->files && $job->databases);
    }

    public function test_a_push_with_files_from_a_source_without_databases_is_accepted(): void
    {
        [$from, $to] = $this->classicPair(withDatabase: false);

        $response = $this->postJson("/api/projects/{$from->username}/push", ['target' => $to->username]);

        $response->assertStatus(202);
        Queue::assertPushed(PushState::class);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function classicPair(bool $withDatabase): array
    {
        $from = $this->makeUser('shop-stg', ['template' => 'default', 'mysql_prefix' => 'shopstg_']);
        $to = $this->makeUser('shop-live', ['template' => 'default', 'mysql_prefix' => 'shoplive_']);
        $from->staging = $to->id;
        $from->save();
        if ($withDatabase) {
            $from->mysqlDatabases()->create(['database' => 'shopstg_wp']);
        }

        return [$from->refresh(), $to->refresh()];
    }
}
