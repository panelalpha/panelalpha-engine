<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\System;
use App\System\Services\Mysql;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\WebserverInterface;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A suspend or unsuspend shows only in the project's own vhosts, so only those are rendered: rendering every site of
 * a busy host can outlast the panel's 30-second wait.
 */
class ProjectSuspendRendersOwnVhostsHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> */
    public array $calls = [];

    public bool $litespeedBackend = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);

        $shop = $this->makeUser('shop', ['template' => 'default']);
        $this->makeMainDomain($shop, 'shop.test');
        $this->makeMainDomain($shop, 'www.shop.test');
        $other = $this->makeUser('other', ['template' => 'default']);
        $this->makeMainDomain($other, 'other.test');

        $this->app->instance(System::class, new class($this) extends System
        {
            private ?Webserver $webserver = null;

            public function __construct(private readonly ProjectSuspendRendersOwnVhostsHttpTest $test) {}

            public function mysql(): Mysql
            {
                return new RecordingMysql();
            }

            public function webserver(): Webserver
            {
                return $this->webserver ??= $this->test->webserver($this);
            }
        });
    }

    public function test_a_suspend_renders_the_project_s_vhosts_and_no_other_site(): void
    {
        $this->putJson('/api/projects/shop/suspend')
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('reload_pending', false);

        $this->assertSame(['front shop.test', 'front www.shop.test', 'reload'], $this->calls);
    }

    public function test_an_unsuspend_renders_the_project_s_vhosts_and_no_other_site(): void
    {
        $this->putJson('/api/projects/shop/suspend')->assertOk();
        $this->calls = [];

        $this->putJson('/api/projects/shop/unsuspend')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('reload_pending', false);

        $this->assertSame(['front shop.test', 'front www.shop.test', 'reload'], $this->calls);
    }

    public function test_a_litespeed_backend_that_writes_one_file_for_every_site_writes_it_once(): void
    {
        $this->litespeedBackend = true;

        $this->putJson('/api/projects/shop/suspend')->assertOk();

        $this->assertSame(['front shop.test', 'front www.shop.test', 'backend every site', 'reload'], $this->calls);
    }

    public function webserver(System $system): Webserver
    {
        $test = $this;
        $front = new class($system, $test) extends NginxProxy
        {
            public function __construct(System $system, private readonly ProjectSuspendRendersOwnVhostsHttpTest $test)
            {
                parent::__construct($system);
            }

            public function rebuildDomainConfig(Domain $domain): void
            {
                $this->test->calls[] = 'front '.$domain->domain;
            }

            public function rebuildConfig(?array $domains = null): void
            {
                $this->test->calls[] = 'front every site';
            }
        };
        $backend = ! $this->litespeedBackend ? null : new class($system, $test) extends Openlitespeed
        {
            public function __construct(System $system, private readonly ProjectSuspendRendersOwnVhostsHttpTest $test)
            {
                parent::__construct($system);
            }

            public function rebuildDomainConfig(Domain $domain): void
            {
                $this->test->calls[] = 'backend '.$domain->domain;
            }

            public function rebuildConfig(?array $domains = null): void
            {
                $this->test->calls[] = 'backend every site';
            }
        };

        return new class($system, $test, $front, $backend) extends Webserver
        {
            public function __construct(
                System $system,
                private readonly ProjectSuspendRendersOwnVhostsHttpTest $test,
                private readonly WebserverInterface $front,
                private readonly ?WebserverInterface $backend,
            ) {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $this->front;
            }

            public function phpServerDriver(): ?WebserverInterface
            {
                return $this->backend;
            }

            public function internalProxyDriver(): ?NginxProxy
            {
                return null;
            }

            public function renderConfiguration(bool $reload = false): void
            {
                $this->test->calls[] = 'every site';
            }

            public function rebuildConfig(?array $domains = null): void
            {
                $this->test->calls[] = 'every site';
            }

            public function reload(bool $rebindIpListeners = false): void
            {
                $this->test->calls[] = 'reload';
            }
        };
    }
}
