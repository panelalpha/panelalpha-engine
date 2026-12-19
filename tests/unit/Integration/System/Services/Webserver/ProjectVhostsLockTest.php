<?php

namespace Tests\Integration\System\Services\Webserver;

use App\Models\Domain;
use App\System;
use App\System\Filesystem;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxConfigInstall;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\WebserverInterface;
use ArrayObject;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A suspend rendered its project's vhosts without the vhost lock, and `nginx -t` ran outside it for every render: a
 * PHP version change rendering the same vhost wrote it back with the status it had read before the suspend, and a test
 * beside another project's half-made domain refused a valid change with 409 webserver_config_rejected.
 */
class ProjectVhostsLockTest extends TestCase
{
    use InMemoryDatabase;

    private const VHOST = '/opt/engine/webserver-config/nginx-proxy/vhosts/shop.test.conf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['webserver.vhost_lock_wait_seconds' => 1]);
    }

    public function test_a_projects_vhosts_are_rendered_holding_the_lock_and_a_removed_domain_is_skipped(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind'], 'shop.test');
        $kept = $this->makeMainDomain($user, 'shop.test');
        $removed = Domain::make(['user_id' => $user->id, 'domain' => 'gone.test', 'type' => 'addon', 'details' => []]);
        $removed->save();
        // Removed by a rename on another worker after the suspend read the project's domains.
        Domain::query()->whereKey($removed->getKey())->delete();
        $written = new ArrayObject;

        $this->webserver($written)->rebuildProjectDomains($kept, $removed);

        $this->assertSame(['shop.test:held'], $written->getArrayCopy());
        $this->assertSame('free', VhostLockTest::lockState(), 'released once the render is done');
    }

    public function test_nginx_tests_a_single_file_holding_the_lock(): void
    {
        $system = $this->nginxHost();

        (new NginxConfigInstall($system, static fn (): string => 'sites-proxy'))->write(self::VHOST, "server {}\n");

        $this->assertSame(['test:held'], $system->steps->getArrayCopy());
        $this->assertSame('free', VhostLockTest::lockState());
    }

    public function test_nginx_tests_a_batch_holding_the_lock(): void
    {
        $system = $this->nginxHost();
        $install = new NginxConfigInstall($system, static fn (): string => 'sites-proxy');

        $install->batch(static fn () => $install->write(self::VHOST, "server {}\n"));

        $this->assertSame(['test:held'], $system->steps->getArrayCopy());
    }

    private function webserver(ArrayObject $written): Webserver
    {
        $system = new System;

        return new class($system, $written) extends Webserver
        {
            public function __construct(private readonly System $host, private readonly ArrayObject $written)
            {
                parent::__construct($host);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return new class($this->host, $this->written) extends Nginx
                {
                    public function __construct(System $system, private readonly ArrayObject $written)
                    {
                        parent::__construct($system);
                    }

                    public function rebuildDomainConfig(Domain $domain): void
                    {
                        $this->written[] = $domain->domain.':'.VhostLockTest::lockState();
                    }
                };
            }

            public function phpServerDriver(): ?WebserverInterface
            {
                return null;
            }

            public function internalProxyDriver(): ?NginxProxy
            {
                return null;
            }
        };
    }

    /** A host whose vhosts directory holds no file yet, recording each `nginx -t` and whether the lock was held. */
    private function nginxHost(): System
    {
        return new class extends System
        {
            public ArrayObject $steps;

            public function __construct()
            {
                $this->steps = new ArrayObject;
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function cat(string $path): ?string
                    {
                        return null;
                    }

                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void {}
                };
            }

            public function webserver(): Webserver
            {
                return new class($this, $this->steps) extends Webserver
                {
                    public function __construct(System $system, private readonly ArrayObject $steps)
                    {
                        parent::__construct($system);
                    }

                    public function nginxConfigRefusal(string $service = 'sites-http'): ?string
                    {
                        $this->steps[] = 'test:'.VhostLockTest::lockState();

                        return null;
                    }
                };
            }
        };
    }
}
