<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\Runtime;
use Mockery;
use Mockery\MockInterface;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** Redis reads its settings when it starts, so a new `redis_config` says when it applies. */
class ProjectRedisSettingsUpdateTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_new_redis_settings_are_stored_with_a_warning_that_a_rebuild_applies_them(): void
    {
        $user = $this->makeUser('site', ['template' => 'wordpress']);
        /** @var PhpHosting&MockInterface $runtime */
        $runtime = Mockery::mock(PhpHosting::class);
        $project = new class(new System, $user, $runtime) extends ProjectAggregate
        {
            public function __construct(System $system, User $user, private readonly Runtime $fake)
            {
                parent::__construct($system, $user);
            }

            public function runtime(): Runtime
            {
                return $this->fake;
            }
        };
        $this->app->instance(System::class, new class($project) extends System
        {
            public function __construct(private readonly ProjectAggregate $project) {}

            public function project(User $model): ProjectAggregate
            {
                return $this->project;
            }
        });

        $this->putJson('/api/projects/site', ['redis_config' => "maxmemory 64mb\nmaxmemory-policy volatile-lru"])
            ->assertOk()
            ->assertJsonPath('warnings', [
                'The Redis settings are saved, but Redis keeps its current ones until the project is next rebuilt: '
                    .'rebuild the project to apply them.',
            ]);

        $this->assertSame("maxmemory 64mb\nmaxmemory-policy volatile-lru", User::findByUsernameOrFail('site')->getDetails()['redis_config'] ?? null);
    }

    /** Each was answered 200 and replaced by the default when Redis next started. */
    public function test_a_value_redis_would_not_take_is_refused_and_not_stored(): void
    {
        $this->makeUser('site', ['template' => 'wordpress', 'redis_config' => 'maxmemory 64mb']);

        foreach (['maxmemory abc', 'maxmemory 2tb', 'save sometimes', 'hz -1', 'maxmemory-samples 65', "maxmemory 64mb\nmaxmemory-policy most-used", 'activedefrag maybe', 'activedefrag yes'] as $config) {
            $response = $this->putJson('/api/projects/site', ['redis_config' => $config]);

            $response->assertStatus(422);
            $this->assertArrayHasKey('redis_config', (array) $response->json('errors'), $config);
            $this->assertSame('maxmemory 64mb', User::findByUsernameOrFail('site')->getDetails()['redis_config'] ?? null, $config);
        }
    }

    /** The account image's Redis is built without the allocator active defragmentation needs, and does not start. */
    public function test_active_defragmentation_is_refused_with_why(): void
    {
        $this->makeUser('site', ['template' => 'wordpress']);

        $this->putJson('/api/projects/site', ['redis_config' => "activedefrag yes\nmaxmemory 128mb"])
            ->assertStatus(422)
            ->assertJsonPath('errors.redis_config.0', 'activedefrag yes is not a value Redis takes for activedefrag: no, since the bundled Redis is built without the allocator active defragmentation needs.');
        $this->putJson('/api/projects/site', ['redis_config' => 'activedefrag no'])->assertOk();
    }

    public function test_the_refusal_names_the_line_and_what_redis_takes(): void
    {
        $this->makeUser('site', ['template' => 'wordpress']);

        $this->putJson('/api/projects/site', ['redis_config' => "maxmemory 64mb\nhz -1"])
            ->assertStatus(422)
            ->assertJsonPath('errors.redis_config.0', 'hz -1 is not a value Redis takes for hz: a whole number from 0 to 2147483647.');
    }
}
