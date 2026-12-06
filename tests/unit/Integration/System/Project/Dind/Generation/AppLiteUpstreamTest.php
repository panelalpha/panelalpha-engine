<?php

namespace Tests\Integration\System\Project\Dind\Generation;

use App\System\Project\Dind\Generation\AppLiteUpstream;
use App\System\Services\Webserver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Tests\TestCase;

/**
 * The engine's panel is reached through the front's catch-all (its address is an IP, and a proxy rule names a domain),
 * so a redeploy that keeps it served from a second copy has to move that catch-all with the rules. These pin which
 * config the front reads, and that a move renders and reloads exactly once.
 */
#[AllowMockObjectsWithoutExpectations]
class AppLiteUpstreamTest extends TestCase
{
    private int $renders = 0;

    private int $reloads = 0;

    private function webserver(): Webserver
    {
        $webserver = $this->createMock(Webserver::class);
        $webserver->method('rebuildConfig')->willReturnCallback(function (): void {
            $this->renders++;
        });
        $webserver->method('reloadRouting')->willReturnCallback(function (): void {
            $this->reloads++;
        });

        return $webserver;
    }

    private function frontNames(string $host, int $port): void
    {
        config([
            'env.APP_LITE_PROXY_ENABLED' => true,
            'env.APP_LITE_PROXY_CA_HOST' => $host,
            'env.APP_LITE_PROXY_CA_PORT' => $port,
            'env.APP_LITE_PROXY_AA_HOST' => $host,
            'env.APP_LITE_PROXY_AA_PORT' => $port,
        ]);
    }

    public function test_the_port_the_front_sends_the_panels_traffic_to(): void
    {
        $this->frontNames('panel', 80);

        $this->assertSame(80, (new AppLiteUpstream($this->webserver(), 'panel'))->port());
    }

    public function test_another_project_is_not_the_panels_front(): void
    {
        $this->frontNames('panel', 80);

        $this->assertNull((new AppLiteUpstream($this->webserver(), 'shop'))->port());
    }

    public function test_no_front_at_all_is_no_port(): void
    {
        $this->frontNames('panel', 80);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);

        $this->assertNull((new AppLiteUpstream($this->webserver(), 'panel'))->port());
    }

    public function test_a_move_points_both_upstreams_at_the_copy_and_renders_once(): void
    {
        $this->frontNames('panel', 80);
        $upstream = new AppLiteUpstream($this->webserver(), 'panel');

        $this->assertTrue($upstream->moveTo(32776));

        $this->assertSame('32776', (string) config('env.APP_LITE_PROXY_CA_PORT'));
        $this->assertSame('32776', (string) config('env.APP_LITE_PROXY_AA_PORT'));
        $this->assertSame(1, $this->renders, 'one render for both upstreams');
        $this->assertSame(1, $this->reloads, 'a port change moves no listener: a reload, not a restart');
    }

    public function test_only_the_upstream_that_names_this_project_moves(): void
    {
        $this->frontNames('panel', 80);
        config(['env.APP_LITE_PROXY_AA_HOST' => 'elsewhere', 'env.APP_LITE_PROXY_AA_PORT' => 8080]);

        $this->assertTrue((new AppLiteUpstream($this->webserver(), 'panel'))->moveTo(32776));
        $this->assertSame('32776', (string) config('env.APP_LITE_PROXY_CA_PORT'));
        $this->assertSame('8080', (string) config('env.APP_LITE_PROXY_AA_PORT'));
    }

    public function test_moving_to_the_port_it_already_names_renders_nothing(): void
    {
        $this->frontNames('panel', 80);

        $this->assertFalse((new AppLiteUpstream($this->webserver(), 'panel'))->moveTo(80));
        $this->assertSame(0, $this->renders);
        $this->assertSame(0, $this->reloads);
    }

    public function test_the_front_is_moved_back_to_the_container_that_replaced_the_copy(): void
    {
        $this->frontNames('panel', 80);
        $upstream = new AppLiteUpstream($this->webserver(), 'panel');

        $upstream->moveTo(32776);
        $this->assertTrue($upstream->moveTo(80));

        $this->assertSame('80', (string) config('env.APP_LITE_PROXY_CA_PORT'));
        $this->assertSame(2, $this->renders);
    }
}
