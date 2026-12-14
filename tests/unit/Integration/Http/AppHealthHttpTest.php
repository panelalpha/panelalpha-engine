<?php

namespace Tests\Integration\Http;

use App\Http\Controllers\User\AppHealthController;
use App\Http\Middleware\Authenticate;
use App\Http\Middleware\LimitConcurrentRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/** GET /projects/{project}/app/health on a container project, and the stored-secrets check it adds when one cannot be read. */
class AppHealthHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->useAppKey(str_repeat('k', 32));
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_an_app_with_no_ports_has_nothing_to_probe(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->broker->answer('files.isFile', exit: 1, match: '/home/shop/project/');

        $this->getJson('/api/projects/shop/app/health?timeout=2&attempts=1')
            ->assertOk()
            ->assertExactJson(['data' => ['healthy' => null, 'ports' => []]]);
    }

    public function test_an_env_file_that_leaves_the_home_is_not_read(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->broker->answer('files.existingRealPaths', "/home/shop\n/etc/shadow\n");

        $this->getJson('/api/projects/shop/app/health')
            ->assertOk()
            ->assertJsonPath('data.healthy', false)
            ->assertJsonPath('data.error', "could not read the application compose file: Refusing to read '/home/shop/project/.env': it resolves to a file outside /home/shop.");
    }

    public function test_a_secret_the_key_cannot_decode_is_reported_as_a_check(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'git_token' => 'ghp_old']);
        $this->useAppKey(str_repeat('x', 32));

        $this->getJson('/api/projects/shop/app/health')
            ->assertOk()
            ->assertJsonPath('data.checks.0.title', 'Stored secrets cannot be decoded.')
            ->assertJsonPath('data.checks.0.evidence.secrets', ['git_token']);
    }

    public function test_probe_limits_are_held_to_their_range(): void
    {
        $this->makeUser('shop', ['template' => 'dind']);

        $this->getJson('/api/projects/shop/app/health?timeout=60&attempts=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['timeout', 'attempts']);
    }

    /** A probe holds a PHP-FPM worker while the app keeps it waiting: a burst of them must not take the whole pool. */
    public function test_only_a_few_health_checks_run_at_once_across_every_caller(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/projects/shop/app/health', 'GET'));
        $limits = array_values(array_filter(
            $route->gatherMiddleware(),
            static fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, LimitConcurrentRequests::class.':app-health,'),
        ));

        $this->assertCount(1, $limits);
        [, $arguments] = explode(':', $limits[0], 2);
        [, $limit] = explode(',', $arguments);
        $this->assertGreaterThanOrEqual(1, (int) $limit);
        $this->assertLessThanOrEqual(4, (int) $limit);
    }

    public function test_a_check_over_the_limit_is_refused_before_anything_is_probed(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        // Every slot a limit as large as the whole worker pool could have.
        for ($slot = 1; $slot <= 16; $slot++) {
            $this->assertTrue(Cache::lock('concurrent-requests:app-health'.$slot, 60, 'other-worker')->get());
        }

        $this->getJson('/api/projects/shop/app/health')
            ->assertStatus(429)
            ->assertHeader('Retry-After');
        $this->assertSame([], $this->broker->requests());
    }

    public function test_one_check_waits_on_the_app_a_bounded_time_whatever_it_asks(): void
    {
        foreach (range(1, 30) as $timeout) {
            foreach (range(1, 10) as $attempts) {
                $kept = AppHealthController::attemptsWithin($timeout, $attempts);
                $this->assertGreaterThanOrEqual(1, $kept);
                $this->assertLessThanOrEqual($attempts, $kept);
                $this->assertLessThanOrEqual(max($timeout, AppHealthController::PROBE_SECONDS), $timeout * $kept, "timeout={$timeout} attempts={$attempts}");
            }
        }
        $this->assertSame(3, AppHealthController::attemptsWithin(5, 3), 'the default stays as it is');
    }

    public function test_a_project_that_is_not_a_container_project_is_refused(): void
    {
        $this->makeUser('classic', ['template' => 'default']);

        $this->getJson('/api/projects/classic/app/health')
            ->assertForbidden()
            ->assertExactJson(['message' => 'App health checks work only on container projects (template dind).']);
    }

    private function useAppKey(string $key): void
    {
        config(['app.key' => 'base64:' . base64_encode($key)]);
        $this->app->forgetInstance('encrypter');
        Facade::clearResolvedInstances();
    }
}
