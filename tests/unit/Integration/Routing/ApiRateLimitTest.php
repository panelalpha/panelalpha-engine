<?php

namespace Tests\Integration\Routing;

use App\Auth\TokenAbilities;
use App\Models\Admin;
use App\Support\RateLimitWindow;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use App\Http\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `throttle:api` was commented out of the api group, so
 * /api answered a token, or a tokenless route, as fast as anyone could ask.
 */
class ApiRateLimitTest extends TestCase
{
    use InMemoryDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_api_group_is_throttled(): void
    {
        $group = $this->app->make(HttpKernel::class)->getMiddlewareGroups()['api'];

        $this->assertContains('throttle:api', $group);
    }

    public function test_an_authenticated_caller_is_counted_per_token(): void
    {
        $limit = $this->limitFor($this->requestWithToken(7));

        $this->assertSame(3000, $limit->maxAttempts);
        $this->assertSame(60, $limit->decaySeconds);
        $this->assertSame('token:7', $limit->key);
    }

    public function test_anyone_else_is_counted_per_address(): void
    {
        $limit = $this->limitFor(Request::create('/api/projects', 'GET', [], [], [], ['REMOTE_ADDR' => TestNetwork::public(7)]));

        $this->assertSame(120, $limit->maxAttempts);
        $this->assertSame('ip:'.TestNetwork::public(7), $limit->key);
    }

    public function test_zero_turns_a_limit_off(): void
    {
        config(['auth.api_rate_limit.per_token' => 0, 'auth.api_rate_limit.per_ip' => 0]);

        $this->assertInstanceOf(Unlimited::class, $this->limitFor($this->requestWithToken(7)));
        $this->assertInstanceOf(Unlimited::class, $this->limitFor(Request::create('/api/projects')));
    }

    public function test_a_flood_on_a_tokenless_route_gets_429(): void
    {
        // The phpMyAdmin exchange takes no token; PmaSso answers 404 to this
        // address, and the group throttle counts the attempts before it does.
        config(['auth.api_rate_limit.per_ip' => 2]);

        $this->assertSame(404, $this->exchangeFrom(TestNetwork::public2(23)));
        $this->assertSame(404, $this->exchangeFrom(TestNetwork::public2(23)));
        $this->assertSame(429, $this->exchangeFrom(TestNetwork::public2(23)));

        // Another address has its own bucket.
        $this->assertSame(404, $this->exchangeFrom(TestNetwork::public2(24)));
    }

    public function test_a_window_opened_while_the_clock_ran_ahead_ends_when_the_clock_is_set_back(): void
    {
        // The licence offline tests move the clock days ahead and back. The cache
        // keeps the window's absolute end, so without the check the address stayed
        // at 429 until the clock caught up again.
        config(['auth.api_rate_limit.per_ip' => 2]);
        $address = TestNetwork::public2(31);

        Carbon::setTestNow(Carbon::now()->addDays(3));
        $this->exchangeFrom($address);
        $this->exchangeFrom($address);
        $this->assertSame(429, $this->exchangeFrom($address));

        Carbon::setTestNow();
        $this->assertSame(404, $this->exchangeFrom($address));
    }

    public function test_a_window_still_running_under_this_clock_is_kept(): void
    {
        config(['auth.api_rate_limit.per_ip' => 2]);
        $address = TestNetwork::public2(32);

        $this->exchangeFrom($address);
        $this->exchangeFrom($address);
        Carbon::setTestNow(Carbon::now()->addSeconds(30));

        $this->assertSame(429, $this->exchangeFrom($address));
    }

    public function test_only_a_window_longer_than_its_own_length_is_forgotten(): void
    {
        $limiter = $this->app->make(CacheRateLimiter::class);
        $limiter->hit('clock-check', 60);

        RateLimitWindow::forgetIfFromAnotherClock($limiter, 'clock-check', 60);
        $this->assertSame(1, $limiter->attempts('clock-check'));

        RateLimitWindow::forgetIfFromAnotherClock($limiter, 'clock-check', 30);
        $this->assertSame(0, $limiter->attempts('clock-check'));
    }

    public function test_the_panels_token_is_never_counted_against_its_address(): void
    {
        // The panel calls from one address all day: a token's calls go to the
        // token's own budget, never to the 120 a minute an address gets.
        $this->bootInMemoryDatabase();
        config(['auth.api_rate_limit.per_ip' => 1]);
        $address = TestNetwork::public2(33);
        $token = Admin::rootAccount()->createToken('panel', TokenAbilities::build(api: true, mcp: false))->plainTextToken;

        foreach (range(1, 3) as $call) {
            $this->withServerVariables(['REMOTE_ADDR' => $address])
                ->withToken($token)
                ->getJson('/api/api-tokens')
                ->assertOk()
                ->assertHeader('X-RateLimit-Limit', '3000');
        }

        // The same address without a token still has its own, small budget.
        $this->withoutToken();
        $this->app['auth']->forgetGuards();
        $this->assertSame(404, $this->exchangeFrom($address));
        $this->assertSame(429, $this->exchangeFrom($address));
    }

    private function exchangeFrom(string $address): int
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->putJson('/api/mysql/phpmyadmin-sso-token', ['token' => 'x'])
            ->status();
    }

    public function test_the_site_password_subrequests_are_not_throttled(): void
    {
        // sites-http asks these for every request to a protected site, all from
        // one gateway address; one bucket for all of them would lock sites out.
        foreach (['check', 'gate'] as $action) {
            $this->assertNotContains(
                ThrottleRequests::class . ':api',
                $this->middlewareOf('GET', "/api/internal/site-password/alice/{$action}"),
                "site-password {$action} is throttled"
            );
        }

        // The password form is a visitor's own request, forwarded with its
        // address, and a brute-force target: it stays counted.
        $this->assertContains(
            ThrottleRequests::class . ':api',
            $this->middlewareOf('POST', '/api/internal/site-password/alice/login')
        );
        $this->assertContains(ThrottleRequests::class . ':api', $this->middlewareOf('GET', '/api/projects'));
    }

    private function limitFor(Request $request): Limit
    {
        $limiter = RateLimiter::limiter('api');
        $this->assertNotNull($limiter, 'no `api` rate limiter is defined');

        $limit = $limiter($request);
        $this->assertInstanceOf(Limit::class, $limit);

        return $limit;
    }

    private function requestWithToken(int $id): Request
    {
        $request = Request::create('/api/projects', 'GET', [], [], [], ['REMOTE_ADDR' => TestNetwork::public(7)]);
        $user = new class ($id) {
            public function __construct(private int $id)
            {
            }

            public function currentAccessToken(): object
            {
                return (object) ['id' => $this->id];
            }
        };
        $request->setUserResolver(static fn () => $user);

        return $request;
    }

    /**
     * @return list<string>
     */
    private function middlewareOf(string $method, string $uri): array
    {
        $route = Route::getRoutes()->match(Request::create($uri, $method));

        return array_values(array_map('strval', $this->app->make('router')->gatherRouteMiddleware($route)));
    }
}
