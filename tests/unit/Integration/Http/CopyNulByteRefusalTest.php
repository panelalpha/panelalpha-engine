<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Project\ProjectCopier;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A lone NUL as a clone's or staging copy's `domain` or `new_username` passed validation, since Laravel skips the rules
 * for a string trim() empties: it left a ghost project or a pending staging copy behind, or answered 500 from the root
 * command. It is refused on the field, and nothing is made.
 */
class CopyNulByteRefusalTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        // The copying itself is not what is tested: a clone the checks let through stops here.
        $this->app->instance(ProjectCopier::class, new class extends ProjectCopier
        {
            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                return [];
            }
        });
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    /** @return array<string, array{string, array<string, string>, string}> */
    public static function bodiesWithANul(): array
    {
        return [
            'clone domain' => ['clone', ['new_username' => 'dnu', 'domain' => "\0"], 'domain'],
            'clone new_username' => ['clone', ['new_username' => "\0"], 'new_username'],
            'staging domain' => ['staging', ['new_username' => 'dnu', 'domain' => "\0"], 'domain'],
            'staging new_username' => ['staging', ['new_username' => "\0"], 'new_username'],
        ];
    }

    /** @param  array<string, string>  $body */
    #[DataProvider('bodiesWithANul')]
    public function test_a_lone_nul_is_refused_on_its_field_and_nothing_is_made(string $action, array $body, string $field): void
    {
        $response = $this->postJson("/api/projects/shop/{$action}", $body);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(['The '.str_replace('_', ' ', $field).' field cannot contain a NUL byte.'], $response->json("errors.{$field}"));
        $this->assertSame(['shop'], User::query()->pluck('username')->all());
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }
}
