<?php

namespace Tests\Unit\System\Services;

use App\Models\Domain;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Apache;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The engine's webserver hands every operation to the driver of the current webserver, unchanged. */
class WebserverDelegationTest extends TestCase
{
    /** @return iterable<string, array{string, class-string}> */
    public static function slugs(): iterable
    {
        yield 'litespeed' => ['litespeed', Litespeed::class];
        yield 'openlitespeed' => ['openlitespeed', Openlitespeed::class];
        yield 'apache' => ['apache', Apache::class];
        yield 'nginx' => ['nginx', Nginx::class];
        yield 'nginx-proxy' => ['nginx-proxy', NginxProxy::class];
    }

    /** @param class-string $class */
    #[DataProvider('slugs')]
    public function test_each_slug_picks_its_driver(string $slug, string $class): void
    {
        $this->assertInstanceOf($class, (new Webserver(new System()))->driver($slug));
    }

    public function test_an_unknown_slug_is_refused(): void
    {
        $this->expectExceptionMessage('Invalid webserver: caddy');

        (new Webserver(new System()))->driver('caddy');
    }

    /** @return iterable<string, array{string, list<mixed>, mixed}> */
    public static function operations(): iterable
    {
        yield 'resetWebPanelPassword' => ['resetWebPanelPassword', [], 'new-password'];
        yield 'updateConfig' => ['updateConfig', ['serial_number', 'ABC'], null];
        yield 'rebuildConfig' => ['rebuildConfig', [null], null];
        yield 'reload' => ['reload', [true], null];
        yield 'reloadRouting' => ['reloadRouting', [], null];
        yield 'needsIpListenerRebind' => ['needsIpListenerRebind', [], true];
        yield 'restart' => ['restart', [], null];
        yield 'listDomains' => ['listDomains', [], ['alice.test', 'bob.test']];
        yield 'deleteDomainConfig' => ['deleteDomainConfig', ['alice.test'], null];
        yield 'deleteDomainsConfigs' => ['deleteDomainsConfigs', [['alice.test', 'bob.test']], null];
        yield 'deleteDomainLogsDir' => ['deleteDomainLogsDir', ['alice.test'], null];
        yield 'deleteDomainsLogsDirs' => ['deleteDomainsLogsDirs', [['alice.test']], null];
        yield 'toggleModsecurity' => ['toggleModsecurity', [], null];
        yield 'toggleLscache' => ['toggleLscache', [], null];
    }

    /** @param list<mixed> $arguments */
    #[DataProvider('operations')]
    public function test_an_operation_reaches_the_driver_with_its_arguments(string $method, array $arguments, mixed $answer): void
    {
        $driver = $this->createMock(WebserverInterface::class);
        $expectation = $driver->expects($this->once())->method($method)->with(...$arguments);
        if ($answer !== null) {
            $expectation->willReturn($answer);
        }

        $result = $this->webserver($driver)->{$method}(...$arguments);

        $this->assertSame($answer, $result);
    }

    public function test_a_domain_operation_hands_the_same_domain_on(): void
    {
        $domain = $this->createStub(Domain::class);
        $driver = $this->createMock(WebserverInterface::class);
        $driver->expects($this->once())->method('rebuildDomainConfig')->with($this->identicalTo($domain));
        $driver->expects($this->once())->method('addDomain')->with($this->identicalTo($domain));

        $webserver = $this->webserver($driver);
        $this->underTheVhostLock(static function () use ($webserver, $domain): void {
            $webserver->rebuildDomainConfig($domain);
            $webserver->addDomain($domain);
        });
    }

    public function test_only_nginx_proxy_has_proxy_rule_certificates_to_refresh(): void
    {
        $this->assertFalse($this->webserver($this->createStub(WebserverInterface::class))->refreshProxyRuleCertificates());
    }

    public function test_unchanged_proxy_rule_certificates_do_not_reload(): void
    {
        $driver = $this->createMock(NginxProxy::class);
        $driver->method('refreshProxyRuleCertificates')->willReturn(false);
        $driver->expects($this->never())->method('reloadRouting');

        $this->assertFalse($this->webserver($driver)->refreshProxyRuleCertificates());
    }

    public function test_changed_proxy_rule_certificates_reload_the_routing(): void
    {
        $driver = $this->createMock(NginxProxy::class);
        $driver->method('refreshProxyRuleCertificates')->willReturn(true);
        $driver->expects($this->once())->method('reloadRouting');

        $this->assertTrue($this->webserver($driver)->refreshProxyRuleCertificates());
    }

    /** @return iterable<string, array{string, list<mixed>}> */
    public static function domainOperations(): iterable
    {
        yield 'rebuildConfig' => ['rebuildConfig', [null]];
        yield 'deleteDomainConfig' => ['deleteDomainConfig', ['alice.test']];
        yield 'deleteDomainsConfigs' => ['deleteDomainsConfigs', [['alice.test', 'bob.test']]];
        yield 'deleteDomainLogsDir' => ['deleteDomainLogsDir', ['alice.test']];
        yield 'deleteDomainsLogsDirs' => ['deleteDomainsLogsDirs', [['alice.test']]];
    }

    /** @param list<mixed> $arguments */
    #[DataProvider('domainOperations')]
    public function test_a_shared_php_server_gets_every_domain_operation_too(string $method, array $arguments): void
    {
        $front = $this->createMock(WebserverInterface::class);
        $front->expects($this->once())->method($method)->with(...$arguments);
        $backend = $this->createMock(WebserverInterface::class);
        $backend->expects($this->once())->method($method)->with(...$arguments);

        $this->webserver($front, 'apache', $backend)->{$method}(...$arguments);
    }

    public function test_a_shared_php_server_gets_a_domain_added_and_rebuilt(): void
    {
        $domain = $this->createStub(Domain::class);
        $front = $this->createMock(WebserverInterface::class);
        $front->expects($this->once())->method('addDomain')->with($this->identicalTo($domain));
        $front->expects($this->once())->method('rebuildDomainConfig')->with($this->identicalTo($domain));
        $backend = $this->createMock(WebserverInterface::class);
        $backend->expects($this->once())->method('addDomain')->with($this->identicalTo($domain));
        $backend->expects($this->once())->method('rebuildDomainConfig')->with($this->identicalTo($domain));

        $webserver = $this->webserver($front, 'apache', $backend);
        $this->underTheVhostLock(static function () use ($webserver, $domain): void {
            $webserver->addDomain($domain);
            $webserver->rebuildDomainConfig($domain);
        });
    }

    public function test_litespeed_settings_go_to_the_php_server_not_the_front(): void
    {
        $front = $this->createMock(WebserverInterface::class);
        $front->expects($this->never())->method('updateConfig');
        $front->expects($this->never())->method('toggleLscache');
        $front->expects($this->never())->method('resetWebPanelPassword');
        $backend = $this->createMock(WebserverInterface::class);
        $backend->expects($this->once())->method('updateConfig')->with('serial_number', 'ABC');
        $backend->expects($this->once())->method('toggleLscache');
        $backend->expects($this->once())->method('resetWebPanelPassword')->willReturn('new-password');

        $webserver = $this->webserver($front, 'litespeed', $backend);
        $webserver->updateConfig('serial_number', 'ABC');
        $webserver->toggleLscache();
        $this->assertSame('new-password', $webserver->resetWebPanelPassword());
        $this->assertTrue($webserver->isLiteSpeed());
        $this->assertSame('litespeed', $webserver->phpServingWebserver());
    }

    public function test_the_front_only_operations_skip_the_php_server(): void
    {
        $front = $this->createMock(WebserverInterface::class);
        $front->expects($this->once())->method('reloadRouting');
        $front->expects($this->once())->method('toggleModsecurity');
        $front->expects($this->once())->method('listDomains')->willReturn(['alice.test']);
        $backend = $this->createMock(WebserverInterface::class);
        $backend->expects($this->never())->method('reloadRouting');
        $backend->expects($this->never())->method('toggleModsecurity');
        $backend->expects($this->never())->method('listDomains');

        $webserver = $this->webserver($front, 'nginx', $backend);
        $webserver->reloadRouting();
        $webserver->toggleModsecurity();
        $this->assertSame(['alice.test'], $webserver->listDomains());
    }

    public function test_behind_an_edge_server_a_routing_change_reloads_the_internal_proxy_first(): void
    {
        $calls = new \ArrayObject;
        $edge = $this->createStub(WebserverInterface::class);
        $edge->method('reloadRouting')->willReturnCallback(static function () use ($calls): void {
            $calls[] = 'edge';
        });
        $internal = $this->createStub(NginxProxy::class);
        $internal->method('reloadRouting')->willReturnCallback(static function () use ($calls): void {
            $calls[] = 'internal nginx-proxy';
        });
        $webserver = new class (new System(), $edge, $internal) extends Webserver {
            public function __construct(System $system, private WebserverInterface $front, private NginxProxy $internal)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $this->front;
            }

            public function internalProxyDriver(): ?NginxProxy
            {
                return $this->internal;
            }
        };

        $webserver->reloadRouting();

        // A moved Docker route is the internal proxy's: reloading the edge alone left it where it was.
        $this->assertSame(['internal nginx-proxy', 'edge'], $calls->getArrayCopy());
    }

    public function test_a_php_server_that_is_not_started_yet_does_not_fail_the_front_reload(): void
    {
        $front = $this->createMock(WebserverInterface::class);
        $front->expects($this->once())->method('reload')->with(true);
        $backend = $this->createMock(WebserverInterface::class);
        $backend->expects($this->once())->method('reload')->willThrowException(new \RuntimeException('service "sites-backend" is not running'));
        \Illuminate\Support\Facades\Log::swap(new class {
            public function warning(string $message): void {}
        });

        try {
            $this->webserver($front, 'apache', $backend)->reload(true);
        } finally {
            \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        }
    }

    public function test_the_details_name_the_request_flow(): void
    {
        $front = $this->createStub(WebserverInterface::class);
        $front->method('getDetails')->willReturn(['name' => 'Nginx Proxy', 'version' => '1', 'slug' => 'nginx-proxy', 'metadata' => []]);
        $backend = $this->createStub(WebserverInterface::class);
        $backend->method('getDetails')->willReturn(['name' => 'LiteSpeed', 'version' => '6', 'slug' => 'litespeed', 'metadata' => ['web_panel_port' => 7080]]);

        // `metadata` is a JSON object, so an empty one casts to [] and LiteSpeed's facts to their keys.
        $flow = fn (array $d): array => [$d['slug'], $d['proxy_server'], $d['php_webserver'], $d['php']['runtime'], (array) $d['metadata']];

        $this->assertSame(['nginx-proxy', 'nginx-proxy', 'litespeed', 'lsphp', ['web_panel_port' => 7080]], $flow($this->webserver($front, 'litespeed', $backend)->getDetails()));
        $this->assertSame(['nginx-proxy', 'nginx-proxy', 'apache', 'php-fpm', ['web_panel_port' => 7080]], $flow($this->webserver($front, 'apache', $backend)->getDetails()));
        $this->assertSame(['nginx-proxy', 'nginx-proxy', 'account', 'php-fpm', []], $flow($this->webserver($front)->getDetails()));
        $this->assertArrayNotHasKey('php_server', (array) $this->webserver($front)->getDetails()['metadata']);
    }

    private function webserver(WebserverInterface $driver, string $phpServer = 'account', ?WebserverInterface $backend = null): Webserver
    {
        return new class (new System(), $driver, $phpServer, $backend) extends Webserver {
            public function __construct(System $system, private WebserverInterface $fixed, private string $php, private ?WebserverInterface $backend)
            {
                parent::__construct($system);
            }

            public function getCurrentWebserver(): string
            {
                return 'nginx-proxy';
            }

            /** The webservers that are off are a host's directories, not drivers this test hands in. */
            protected function idleServers(): array
            {
                return [];
            }

            public function phpServer(): string
            {
                return $this->php;
            }

            /** The running containers are the host's, read through the broker: not what this test is about. */
            public function servers(): array
            {
                return [];
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $slug !== null && $slug !== 'nginx-proxy' && $this->backend !== null ? $this->backend : $this->fixed;
            }
        };
    }

    /** A domain change holds the host's vhost lock; an array cache stands in for the engine's. */
    private function underTheVhostLock(callable $change): void
    {
        $previous = Container::getInstance();
        $container = new Container();
        $container->instance('config', new ConfigRepository([]));
        Container::setInstance($container);
        Cache::swap(new CacheRepository(new ArrayStore()));

        try {
            $change();
        } finally {
            Facade::clearResolvedInstances();
            Container::setInstance($previous);
        }
    }
}
