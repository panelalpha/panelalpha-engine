<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\LimitConcurrentRequests;
use App\System\Project\PhpHosting\PhpRuntime;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Long WP-CLI runs hold a PHP-FPM worker each, so they run two at a time per project; a third gets 429 with
 * Retry-After, and another project's run is not held up.
 */
class WpCliSlotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** @return array<string, array{string, string}> */
    public static function longRoutes(): array
    {
        return [
            'command' => ['POST', 'api/projects/{username}/wp/command'],
            'command, old spelling' => ['POST', 'api/projects/{username}/wp-cli/command'],
            'plugin install' => ['POST', 'api/projects/{username}/wp/plugins/install'],
            'plugin update' => ['POST', 'api/projects/{username}/wp/plugins/{plugin}/update'],
            'theme install' => ['POST', 'api/projects/{username}/wp/themes/install'],
            'theme update' => ['POST', 'api/projects/{username}/wp/themes/{theme}/update'],
            'core download' => ['POST', 'api/projects/{username}/wp/core/download'],
            'core install' => ['POST', 'api/projects/{username}/wp/core/install'],
            'core update' => ['POST', 'api/projects/{username}/wp/core/update'],
            'search-replace' => ['POST', 'api/projects/{username}/wp/search-replace'],
            'language' => ['PUT', 'api/projects/{username}/wp/language'],
            'database export' => ['POST', 'api/projects/{username}/wp/database/export'],
            'database import' => ['POST', 'api/projects/{username}/wp/database/import'],
        ];
    }

    #[DataProvider('longRoutes')]
    public function test_a_long_wordpress_route_takes_a_slot_of_its_project(string $method, string $uri): void
    {
        $this->assertContains(
            LimitConcurrentRequests::perProject('wp-cli', 2, PhpRuntime::WP_CLI_SECONDS + 60),
            $this->route($method, $uri)->gatherMiddleware(),
        );
    }

    public function test_a_third_run_on_one_project_is_refused_and_another_project_runs(): void
    {
        $this->holdSlots('alpha', 2);
        $ran = false;

        try {
            $this->handle('alpha', static function () use (&$ran): Response {
                $ran = true;

                return new Response('ran');
            });
            $this->fail('A third run on the project must be refused.');
        } catch (ThrottleRequestsException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertSame((string) LimitConcurrentRequests::RETRY_AFTER_SECONDS, $e->getHeaders()['Retry-After'] ?? null);
        }
        $this->assertFalse($ran);

        $this->assertSame('beta', $this->handle('beta', static fn (): Response => new Response('beta'))->getContent());
    }

    private function route(string $method, string $uri): RoutingRoute
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(static fn (RoutingRoute $route): bool => $route->uri() === $uri && in_array($method, $route->methods(), true));
        $this->assertNotNull($route, "{$method} {$uri}");

        return $route;
    }

    private function handle(string $project, \Closure $next): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/x/'.$project, 'POST');
        $route = (new RoutingRoute('POST', 'x/{username}', []))->bind($request);
        $request->setRouteResolver(static fn (): RoutingRoute => $route);

        return (new LimitConcurrentRequests)->handle($request, $next, 'wp-cli', '2', '60', 'username');
    }

    private function holdSlots(string $project, int $count): void
    {
        for ($slot = 1; $slot <= $count; $slot++) {
            $this->assertTrue(Cache::lock('concurrent-requests:wp-cli:'.$project.':'.$slot, 60, 'other-worker')->get());
        }
    }
}
