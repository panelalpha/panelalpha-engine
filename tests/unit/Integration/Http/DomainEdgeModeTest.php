<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Integrations\Statistics\Statistics;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\WebserverInterface;
use ArrayObject;
use ReflectionProperty;
use Tests\Integration\Integrations\Statistics\FakeStatistics;
use Tests\Integration\System\Webserver\WebserverHostDouble;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * In edge mode a domain change reaches both servers: the edge server on 80/443, which serves PHP sites itself and
 * renders the generic vhost a Docker project's domain is forwarded through, and the internal nginx-proxy on
 * loopback port 8099, which routes that Docker project. No shared PHP webserver runs, so nothing else is asked.
 */
class DomainEdgeModeTest extends TestCase
{
    use InMemoryDatabase;

    private WebserverHostDouble $host;

    /** @var ArrayObject<int, string> */
    private ArrayObject $calls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.KEEP_WEBSERVER_LOGS_FOR_DELETED_DOMAINS' => true]);
        $this->app->instance(Statistics::class, new FakeStatistics);

        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $this->calls = new ArrayObject;
        $this->host->webserver = $this->edgeFacade($this->host, $this->calls);
        $this->memo('currentWebserver', 'apache');
        $this->memo('currentPhpServer', null);
        $this->memo('edge', true);
        $this->app->instance(System::class, $this->host);
    }

    protected function tearDown(): void
    {
        foreach (['currentWebserver', 'currentPhpServer', 'edge'] as $memo) {
            $this->memo($memo, null);
        }
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_php_sites_alias_reaches_the_edge_and_the_internal_proxy(): void
    {
        $this->site('alice', 'shop.test');

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['www2.shop.test']])->assertOk();

        $this->assertSame(['edge rebuild shop.test', 'internal rebuild shop.test'], $this->renders());
        $this->assertContains('edge reload', $this->calls->getArrayCopy());
        $this->assertContains('internal reload', $this->calls->getArrayCopy());
    }

    public function test_a_docker_projects_new_and_deleted_domain_reach_both(): void
    {
        $this->site('bob', 'app.test', ['template' => 'dind']);
        $addon = $this->site('bob', 'api.test', ['template' => 'dind']);

        $addon->projectDomain()->create();
        $addon->projectDomain()->delete();

        $this->assertSame(
            ['edge add api.test', 'internal add api.test', 'edge delete api.test', 'internal delete api.test'],
            $this->renders(),
        );
    }

    /** @return list<string> */
    private function renders(): array
    {
        return array_values(array_filter($this->calls->getArrayCopy(), static fn (string $call): bool => ! str_ends_with($call, 'reload')));
    }

    /** @param array<string, string> $details */
    private function site(string $username, string $name, array $details = []): Domain
    {
        $user = User::findByUsername($username) ?? $this->makeUser($username, ['UID' => 1001, 'GID' => 1001, ...$details], $name);
        $domain = $this->makeMainDomain($user, $name);
        $domain->setDetails(['php_version' => '8.2', 'ssl_disabled' => true]);
        $domain->save();

        return $domain;
    }

    private function memo(string $name, string|bool|null $value): void
    {
        (new ReflectionProperty(Webserver::class, $name))->setValue(null, $value);
    }

    /** @param ArrayObject<int, string> $calls */
    private function edgeFacade(System $system, ArrayObject $calls): Webserver
    {
        $edge = $this->recorder('edge', $calls);
        $internal = new class($system, $calls) extends NginxProxy
        {
            /** @param ArrayObject<int, string> $calls */
            public function __construct(System $system, private ArrayObject $calls)
            {
                parent::__construct($system);
            }

            public function addDomain(Domain $domain): void
            {
                $this->calls[] = 'internal add '.$domain->domain;
            }

            public function rebuildDomainConfig(Domain $domain): void
            {
                $this->calls[] = 'internal rebuild '.$domain->domain;
            }

            public function deleteDomainConfig(string $domainName): void
            {
                $this->calls[] = 'internal delete '.$domainName;
            }

            public function deleteDomainLogsDir(string $domainName): void {}

            public function reload(bool $rebindIpListeners = false): void
            {
                $this->calls[] = 'internal reload';
            }
        };

        return new class($system, $edge, $internal) extends Webserver
        {
            public function __construct(System $system, private WebserverInterface $edgeServer, private NginxProxy $internal)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $slug === null || $slug === 'apache' ? $this->edgeServer : parent::driver($slug);
            }

            public function internalProxyDriver(): ?NginxProxy
            {
                return $this->isEdge() ? $this->internal : null;
            }
        };
    }

    /** @param ArrayObject<int, string> $calls */
    private function recorder(string $who, ArrayObject $calls): WebserverInterface
    {
        $driver = $this->createStub(WebserverInterface::class);
        $driver->method('addDomain')->willReturnCallback(static function (Domain $domain) use ($who, $calls): void {
            $calls[] = "{$who} add {$domain->domain}";
        });
        $driver->method('rebuildDomainConfig')->willReturnCallback(static function (Domain $domain) use ($who, $calls): void {
            $calls[] = "{$who} rebuild {$domain->domain}";
        });
        $driver->method('deleteDomainConfig')->willReturnCallback(static function (string $name) use ($who, $calls): void {
            $calls[] = "{$who} delete {$name}";
        });
        $driver->method('reload')->willReturnCallback(static function () use ($who, $calls): void {
            $calls[] = "{$who} reload";
        });

        return $driver;
    }
}
