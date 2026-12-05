<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Integrations\Statistics\Statistics;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\WebserverInterface;
use ArrayObject;
use ReflectionProperty;
use Tests\Integration\Integrations\Statistics\FakeStatistics;
use Tests\Integration\System\Webserver\WebserverHostDouble;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A domain change made through the API or a project reaches the shared PHP webserver behind nginx-proxy, not the
 * proxy server alone: its vhost there names the new alias and document root, a new domain gets one and a deleted
 * domain loses it, and the PHP webserver is reloaded.
 */
class DomainPhpWebserverHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const VHOSTS = '/opt/engine/webserver-config/nginx/vhosts';

    private WebserverHostDouble $host;

    /** @var ArrayObject<int, string> */
    private ArrayObject $front;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'default_ipv6' => '2001:db8::7',
            'modsec' => json_encode(['mode' => 'on']),
        ]);
        config([
            'env.APP_LITE_PROXY_ENABLED' => false,
            'env.KEEP_WEBSERVER_LOGS_FOR_DELETED_DOMAINS' => true,
        ]);
        $this->app->instance(Statistics::class, new FakeStatistics);

        $templates = dirname(base_path()).'/templates';
        $this->host = new WebserverHostDouble($templates);
        foreach (['webserver-nginx', 'virtualHost-nginx-app-lite'] as $name) {
            $this->host->files["/opt/engine/templates/{$name}.blade.php"] = (string) file_get_contents("{$templates}/{$name}.blade.php");
        }
        $this->front = new ArrayObject;
        $this->host->webserver = $this->facadeWithRecordedFront($this->host, $this->front);
        $this->facadeState('nginx-proxy', 'nginx');
        $this->app->instance(System::class, $this->host);
    }

    protected function tearDown(): void
    {
        $this->facadeState(null, null);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_alias_added_through_the_api_reaches_the_php_webserver(): void
    {
        $this->phpSite('alice', 'shop.test');

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['www2.shop.test']])->assertOk();

        $this->assertStringContainsString('www2.shop.test', $this->host->files[self::VHOSTS.'/shop.test.conf'] ?? '');
        $this->assertContains('rebuild shop.test', $this->front->getArrayCopy(), 'the proxy server gets it too');
        $this->assertNotSame([], $this->phpWebserverReloads(), 'and the PHP webserver is reloaded');
    }

    public function test_a_document_root_change_reaches_the_php_webserver(): void
    {
        $domain = $this->phpSite('alice', 'shop.test');
        $domain->setDocumentRoot('/shop.test/web');
        $domain->save();

        $domain->projectDomain()->rebuild();

        $this->assertStringContainsString('/shop.test/web', $this->host->files[self::VHOSTS.'/shop.test.conf'] ?? '');
    }

    public function test_a_new_domain_gets_a_php_webserver_vhost_and_a_deleted_one_loses_it(): void
    {
        $this->phpSite('alice', 'shop.test');
        $addon = $this->phpSite('alice', 'addon.test', main: false);

        $addon->projectDomain()->create();

        $this->assertArrayHasKey(self::VHOSTS.'/addon.test.conf', $this->host->files);
        $this->assertContains('add addon.test', $this->front->getArrayCopy());

        $addon->projectDomain()->delete();

        $removed = array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'removeIfExists')
            && str_contains($line, self::VHOSTS.'/addon.test.conf'));
        $this->assertNotSame([], $removed, 'the PHP webserver drops its vhost');
        $this->assertContains('delete addon.test', $this->front->getArrayCopy());
    }

    public function test_a_domain_change_on_openlitespeed_renders_it_and_removes_the_backups_its_start_left(): void
    {
        $engine = sys_get_temp_dir().'/domain-ols-'.bin2hex(random_bytes(4));
        $ols = "{$engine}/webserver-config/openlitespeed";
        mkdir("{$ols}/vhosts", 0777, true);
        file_put_contents("{$ols}/httpd_config.conf0", 'x');
        file_put_contents("{$ols}/vhosts/shop.test.conf.txt", 'x');
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates', $engine);
        $this->host->files["{$ols}/httpd_config.conf"] = "serverName engine\n\nlistener Default {\n  address *:80\n  secure 0\n}\n";
        $this->host->webserver = $this->facadeWithRecordedFront($this->host, $this->front);
        $this->facadeState('nginx-proxy', 'openlitespeed');
        $this->app->instance(System::class, $this->host);
        try {
            $this->phpSite('alice', 'shop.test');

            $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['www2.shop.test']])->assertOk();

            $this->assertStringContainsString('www2.shop.test', $this->host->files["{$ols}/httpd_config.conf"]);
            $removals = implode("\n", array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'removeIfExists')));
            $this->assertStringContainsString("{$ols}/httpd_config.conf0", $removals);
            $this->assertStringContainsString("{$ols}/vhosts/shop.test.conf.txt", $removals);
        } finally {
            exec('rm -rf '.escapeshellarg($engine));
        }
    }

    public function test_a_docker_projects_domain_stays_with_the_proxy_server(): void
    {
        $this->phpSite('bob', 'app.test', userDetails: ['template' => 'dind'])->projectDomain()->rebuild();

        $this->assertArrayNotHasKey(self::VHOSTS.'/app.test.conf', $this->host->files);
        $this->assertContains('rebuild app.test', $this->front->getArrayCopy());
    }

    /** @param array<string, string> $userDetails */
    private function phpSite(string $username, string $name, bool $main = true, array $userDetails = []): Domain
    {
        $user = User::findByUsername($username) ?? $this->makeUser($username, ['UID' => 1001, 'GID' => 1001, ...$userDetails], $name);
        $domain = $this->makeMainDomain($user, $name);
        if (! $main) {
            $domain->type = 'addon';
        }
        $domain->setDetails(['php_version' => '8.2', 'ssl_disabled' => true]);
        $domain->save();

        return $domain;
    }

    /** @return list<string> */
    private function phpWebserverReloads(): array
    {
        return array_values(array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'phpServerNginxReload')));
    }

    private function facadeState(?string $front, ?string $phpServer): void
    {
        (new ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $front);
        (new ReflectionProperty(Webserver::class, 'currentPhpServer'))->setValue(null, $phpServer);
    }

    /** @param ArrayObject<int, string> $calls */
    private function facadeWithRecordedFront(System $system, ArrayObject $calls): Webserver
    {
        $front = $this->createStub(WebserverInterface::class);
        $front->method('addDomain')->willReturnCallback(static function (Domain $domain) use ($calls): void {
            $calls[] = 'add '.$domain->domain;
        });
        $front->method('rebuildDomainConfig')->willReturnCallback(static function (Domain $domain) use ($calls): void {
            $calls[] = 'rebuild '.$domain->domain;
        });
        $front->method('deleteDomainConfig')->willReturnCallback(static function (string $name) use ($calls): void {
            $calls[] = 'delete '.$name;
        });

        return new class($system, $front) extends Webserver
        {
            public function __construct(System $system, private WebserverInterface $front)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $slug === null || $slug === 'nginx-proxy' ? $this->front : parent::driver($slug);
            }
        };
    }
}
