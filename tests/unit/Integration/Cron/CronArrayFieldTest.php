<?php

namespace Tests\Integration\Cron;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A list where a cron job field takes a string answers the same 422 under the field's own name, on a create and on an
 * update.
 */
class CronArrayFieldTest extends TestCase
{
    private const JOB = [
        'command' => 'echo hi',
        'minute' => '5',
        'hour' => '2',
        'day_of_month' => '*',
        'month' => '*',
        'day_of_week' => '*',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        (require base_path('database/migrations/2014_10_12_000000_create_users_table.php'))->up();
        $this->withoutMiddleware(Authenticate::class);

        $user = new User;
        $user->username = 'alice';
        $user->domain = 'alice.test';
        $user->password = 'secret';
        $user->setDetails(['template' => 'default']);
        $user->save();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function fields(): array
    {
        return array_combine(array_keys(self::JOB), array_map(static fn (string $field): array => [$field], array_keys(self::JOB)));
    }

    #[DataProvider('fields')]
    public function test_a_list_in_any_field_is_a_422_under_that_field(string $field): void
    {
        foreach ([
            'create' => fn (array $job) => $this->postJson('/api/projects/alice/cron-jobs', $job),
            'update' => fn (array $job) => $this->putJson('/api/projects/alice/cron-jobs/abc', $job),
        ] as $call => $send) {
            $response = $send([$field => ['*']] + self::JOB);

            $this->assertSame(422, $response->getStatusCode(), "{$call}: ".$response->getContent());
            $this->assertSame([$field], array_keys((array) $response->json('errors')), $call);
        }
    }

    /** `prohibited` counts an empty list or object as absent; it must not reach the crontab writer as a service. */
    public function test_an_empty_list_or_object_as_the_service_of_a_php_hosting_job_is_a_422(): void
    {
        foreach (['list' => [], 'object' => new \stdClass] as $shape => $service) {
            foreach ([
                'create' => fn (array $job) => $this->postJson('/api/projects/alice/cron-jobs', $job),
                'update' => fn (array $job) => $this->putJson('/api/projects/alice/cron-jobs/abc', $job),
            ] as $call => $send) {
                $response = $send(['service' => $service] + self::JOB);

                $this->assertSame(422, $response->getStatusCode(), "{$shape} {$call}: ".$response->getContent());
                $this->assertSame(['service'], array_keys((array) $response->json('errors')), "{$shape} {$call}");
            }
        }
    }
}
