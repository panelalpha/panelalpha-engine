<?php

namespace Tests\Integration\System\Webserver;

use App\Lib\Domains\MainDomainRename;
use App\Models\Domain as DomainModel;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Domain as ProjectDomain;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\WebserverInterface;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A main domain rename renders the host once, after its rows are swapped ({@see MainDomainRename}). (Open)LiteSpeed
 * rewrite every site from the saved rows and restart after each rewrite, so a rename on a host with ~95 projects used
 * to render three times and took minutes, which the panel's 30-second call timed out on.
 */
class RenameRendersOnceTest extends TestCase
{
    use InMemoryDatabase;

    private const OLS_CONFIG = '/opt/engine/webserver-config/openlitespeed/httpd_config.conf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_rename_asks_the_host_for_one_render_and_one_reload(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'dind'], 'old.test');
        $this->makeMainDomain($alice, 'old.test');
        $renders = new \ArrayObject;
        $this->bindRenameSystem($alice, $renders);

        MainDomainRename::apply($alice, 'new.test');

        $this->assertSame(
            ['create without render new.test', 'delete without render old.test', 'render new.test', 'reload'],
            $renders->getArrayCopy(),
            'the single render comes after the old name is off and the new row is saved'
        );
        $this->assertSame('new.test', User::findByUsernameOrFail('alice')->domain);
        $this->assertSame(['new.test'], DomainModel::query()->pluck('domain')->all());
    }

    public function test_the_whole_host_front_is_left_unrendered_until_the_rename_renders_it(): void
    {
        $alice = $this->makeUser('alice', [], 'old.test');
        $old = $this->makeMainDomain($alice, 'old.test');
        $host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $config = "serverName engine\n\nlistener Default {\n  address *:80\n  secure 0\n}\n";
        $host->files[self::OLS_CONFIG] = $config;
        $front = $this->openlitespeedFront($host);
        $new = MainDomainRename::replacement($old, 'new.test');
        $new->save();

        $front->addDomain($new, false);
        $front->deleteDomainConfig('old.test', false);

        $this->assertSame([], $this->restarts($host), 'nothing is rendered or restarted before the one render');
        $this->assertSame($config, $host->files[self::OLS_CONFIG], 'the host is left as it was');

        // The rename swaps the rows before it renders ({@see MainDomainRename::replaceDomainRow()}).
        $old->delete();
        $new->save();
        $front->rebuildDomainConfig($new);
        $front->reload(false);

        $this->assertCount(1, $this->restarts($host), 'one restart for the rename');
        $config = $host->files[self::OLS_CONFIG];
        $this->assertStringContainsString('virtualhost new.test {', $config);
        $this->assertStringNotContainsString('virtualhost old.test', $config);
    }

    /** The webserver facade whose front is one OpenLiteSpeed driver on $host and which serves no PHP sites of its own. */
    private function openlitespeedFront(WebserverHostDouble $host): Webserver
    {
        $ols = new Openlitespeed($host);

        return new class($host, $ols) extends Webserver
        {
            public function __construct(private System $hostSystem, private WebserverInterface $ols)
            {
                parent::__construct($hostSystem);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                // The idle vhost-keeping webservers are not part of this: their own files only.
                return $slug === null || $slug === 'openlitespeed' ? $this->ols : new Nginx($this->hostSystem);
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

    /** @return list<string> the restart commands the driver ran */
    private function restarts(WebserverHostDouble $host): array
    {
        return array_values(array_filter($host->journal, static fn (string $entry): bool => str_contains($entry, 'condrestart')));
    }

    /**
     * A host that records what the rename asks of the webserver, with a project whose own vhost calls do not touch it:
     * the host's render, restart and the two name calls are the rename's ({@see Webserver::addDomain()}).
     */
    private function bindRenameSystem(User $user, \ArrayObject $calls): void
    {
        $system = new class($calls) extends System
        {
            public ?Project $fakeProject = null;

            public function __construct(private \ArrayObject $calls) {}

            public function project(User $model): Project
            {
                return $this->fakeProject;
            }

            public function webserver(): Webserver
            {
                $calls = $this->calls;

                return new class($this, $calls) extends Webserver
                {
                    public function __construct(System $system, private \ArrayObject $calls)
                    {
                        parent::__construct($system);
                    }

                    public function rebuildDomainConfig(DomainModel $domain): void
                    {
                        $this->calls->append('render '.$domain->domain);
                    }

                    public function reload(bool $rebindIpListeners = false): void
                    {
                        $this->calls->append('reload');
                    }
                };
            }
        };

        $project = new class($system, $user, $calls) extends Project
        {
            public function __construct(System $system, User $user, private \ArrayObject $calls)
            {
                parent::__construct($system, $user);
            }

            public function domain(DomainModel $domain): ProjectDomain
            {
                return new class($this, $domain, $this->calls) extends ProjectDomain
                {
                    public function __construct(Project $project, DomainModel $domain, private \ArrayObject $calls)
                    {
                        parent::__construct($project, $domain);
                    }

                    public function create(bool $renderOnHost = true): void
                    {
                        $this->calls->append(($renderOnHost ? 'create ' : 'create without render ').$this->model()->domain);
                    }

                    public function delete(bool $keepCertificate = false, bool $renderOnHost = true): void
                    {
                        $this->calls->append(($renderOnHost ? 'delete ' : 'delete without render ').$this->model()->domain);
                    }
                };
            }
        };

        $system->fakeProject = $project;
        $this->app->instance(System::class, $system);
    }
}
