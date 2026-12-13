<?php

namespace Tests\Integration\Overlay;

use App\Lib\Overlay\Overlay;
use App\Lib\Overlay\OverlayService;
use App\Lib\Overlay\OverlayStore;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\VhostLock;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class OverlayServiceTest extends TestCase
{
    public function test_a_project_overlay_re_renders_each_of_its_vhosts_then_reloads_once(): void
    {
        $user = $this->project(['shop.example.test', 'www.shop.example.test']);
        $store = Mockery::mock(OverlayStore::class);
        $store->shouldReceive('setProject')->once()->with($user, Mockery::type(Overlay::class), false);
        $front = Mockery::mock(NginxProxy::class);
        $front->shouldReceive('rebuildDomainConfig')->twice();
        $webserver = $this->webserver($front);
        $webserver->shouldReceive('scheduleWebserverReloadInBackground')->once();

        (new OverlayService($store, $this->system($webserver)))->setProject($user, new Overlay('<p>x</p>'), false);
    }

    /**
     * Each driver was asked for each domain, and the shared OpenLiteSpeed backend's rebuildDomainConfig() rewrites its
     * whole config and every project's vhost: a project-scoped token made the host rewrite every site, 12-13 s a call,
     * three parallel calls at once. Only nginx-proxy writes overlays, so only its vhost of each of the project's
     * domains is written, each under the vhost lock.
     */
    public function test_a_project_overlay_rewrites_only_the_nginx_proxy_vhosts_of_its_own_domains_under_the_vhost_lock(): void
    {
        $user = $this->project(['shop.example.test', 'www.shop.example.test']);
        $store = Mockery::mock(OverlayStore::class);
        $store->shouldReceive('setProject');
        $written = [];
        $front = Mockery::mock(NginxProxy::class);
        $front->shouldReceive('rebuildDomainConfig')->andReturnUsing(function (Domain $domain) use (&$written): void {
            $written[] = $domain->domain;
            $this->assertFalse(Cache::lock(VhostLock::KEY, 5)->get(), 'the vhost lock is held while the vhost is written');
        });
        $webserver = $this->webserver($front);
        $webserver->shouldNotReceive('rebuildDomainConfig', 'rebuildConfig', 'rebuildDomains', 'phpServerDriver');
        $webserver->shouldReceive('scheduleWebserverReloadInBackground')->once();

        (new OverlayService($store, $this->system($webserver)))->setProject($user, new Overlay('<p>x</p>'), true);

        $this->assertSame(['shop.example.test', 'www.shop.example.test'], $written);
    }

    /** Behind an edge server the internal nginx-proxy writes the overlay of the projects it routes; the edge none. */
    public function test_behind_an_edge_server_only_the_internal_nginx_proxy_is_rewritten(): void
    {
        $user = $this->project(['app.example.test']);
        $store = Mockery::mock(OverlayStore::class);
        $store->shouldReceive('setProject');
        $edge = Mockery::mock(WebserverInterface::class);
        $edge->shouldNotReceive('rebuildDomainConfig');
        $internal = Mockery::mock(NginxProxy::class);
        $internal->shouldReceive('rebuildDomainConfig')->once();
        $webserver = $this->webserver($edge, $internal, 'apache');
        $webserver->shouldNotReceive('rebuildDomainConfig');
        $webserver->shouldReceive('scheduleWebserverReloadInBackground')->once();

        (new OverlayService($store, $this->system($webserver)))->setProject($user, new Overlay('<p>x</p>'), true);
    }

    /** A front that writes no overlay (a LiteSpeed server on 80/443) has nothing to render again or reload for it. */
    public function test_a_front_that_writes_no_overlay_is_not_rewritten_or_reloaded(): void
    {
        $user = $this->project(['shop.example.test']);
        $store = Mockery::mock(OverlayStore::class);
        $store->shouldReceive('setProject')->once();
        $front = Mockery::mock(WebserverInterface::class);
        $front->shouldNotReceive('rebuildDomainConfig');
        $webserver = $this->webserver($front, null, 'openlitespeed');
        $webserver->shouldNotReceive('rebuildDomainConfig', 'scheduleWebserverReloadInBackground');

        (new OverlayService($store, $this->system($webserver)))->setProject($user, new Overlay('<p>x</p>'), true);
    }

    public function test_one_vhost_failing_to_render_does_not_stop_the_rest(): void
    {
        $user = $this->project(['a.example.test', 'b.example.test']);
        $store = Mockery::mock(OverlayStore::class);
        $store->shouldReceive('setProject');
        $front = Mockery::mock(NginxProxy::class);
        $front->shouldReceive('rebuildDomainConfig')->once()->andThrow(new \RuntimeException('disk full'));
        $front->shouldReceive('rebuildDomainConfig')->once();
        $webserver = $this->webserver($front);
        $webserver->shouldReceive('scheduleWebserverReloadInBackground')->once();

        (new OverlayService($store, $this->system($webserver)))->removeProject($user);
    }

    public function test_removing_an_absent_global_overlay_touches_nothing(): void
    {
        $store = Mockery::mock(OverlayStore::class);
        $store->shouldReceive('global')->andReturn(null);
        $store->shouldNotReceive('forgetGlobal');
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldNotReceive('scheduleWebserverReloadInBackground');

        (new OverlayService($store, $this->system($webserver)))->removeGlobal();
    }

    private function webserver(WebserverInterface $front, ?NginxProxy $internal = null, string $current = 'nginx-proxy'): Webserver&MockInterface
    {
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('getCurrentWebserver')->andReturn($current);
        $webserver->shouldReceive('driver')->andReturn($front);
        $webserver->shouldReceive('internalProxyDriver')->andReturn($internal);

        return $webserver;
    }

    private function system(Webserver $webserver): System
    {
        $system = Mockery::mock(System::class);
        $system->shouldReceive('webserver')->andReturn($webserver);

        return $system;
    }

    /**
     * @param  list<string>  $domainNames
     */
    private function project(array $domainNames): User
    {
        $user = new User;
        $user->username = 'shop';
        $user->details = ['template' => 'php'];
        $user->setRelation('domains', collect(array_map(static function (string $name): Domain {
            $domain = new Domain;
            $domain->domain = $name;

            return $domain;
        }, $domainNames)));

        return $user;
    }
}
