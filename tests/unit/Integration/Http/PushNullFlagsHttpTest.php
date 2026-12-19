<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\PushState;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The push API marks `files`, `databases` and `tables` nullable, and an explicit null was refused with 422. Null is the
 * documented default: both flags on, every table.
 */
class PushNullFlagsHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        $live = $this->makeUser('nulllive', ['template' => 'dind']);
        $staging = $this->makeUser('nullstg', ['template' => 'dind']);
        $staging->staging = $live->id;
        $staging->save();
    }

    /** @return array<string, array{array<string, null>}> */
    public static function nullFields(): array
    {
        return [
            'files' => [['files' => null]],
            'databases' => [['databases' => null]],
            'tables' => [['tables' => null]],
            'all three' => [['files' => null, 'databases' => null, 'tables' => null]],
        ];
    }

    /** @param  array<string, null>  $nulls */
    #[DataProvider('nullFields')]
    public function test_a_null_field_is_its_default(array $nulls): void
    {
        $response = $this->postJson('/api/projects/nulllive/push', ['target' => 'nullstg', ...$nulls]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $task = Task::query()->findOrFail($response->json('task_id'));
        $this->assertTrue($task->details['files']);
        $this->assertTrue($task->details['databases']);
        $this->assertNull($task->details['tables']);
        Queue::assertPushed(PushState::class, static fn (PushState $job): bool => $job->files && $job->databases && $job->tables === null);
    }

    public function test_a_null_flag_beside_one_turned_off_still_counts_as_on(): void
    {
        $this->postJson('/api/projects/nulllive/push', ['target' => 'nullstg', 'files' => null, 'databases' => false])
            ->assertStatus(202);

        Queue::assertPushed(PushState::class, static fn (PushState $job): bool => $job->files && ! $job->databases);
        $this->assertSame('running', User::findByUsername('nullstg')?->asyncStatus()['push'] ?? null);
    }
}
