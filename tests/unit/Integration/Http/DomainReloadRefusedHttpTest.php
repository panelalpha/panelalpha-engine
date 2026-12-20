<?php

namespace Tests\Integration\Http;

use App\Exceptions\DockerErrorException;
use App\Exceptions\WebserverConfigRejectedException;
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
 * A reload nginx refuses is not sent and the request says so, rather than answering 200/201 while nothing reaches the
 * running server; an alias change that makes the config invalid is put back and refused.
 */
class DomainReloadRefusedHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** @var ArrayObject<int, string> */
    private ArrayObject $calls;

    private bool $refuse = true;

    /** Thrown once by the next domain render, as the project's own webserver failing it would. */
    private ?\Throwable $renderFails = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.KEEP_WEBSERVER_LOGS_FOR_DELETED_DOMAINS' => true]);
        $this->app->instance(Statistics::class, new FakeStatistics);

        $host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $this->calls = new ArrayObject;
        $host->webserver = $this->facade($host);
        $this->memo('currentWebserver', 'nginx-proxy');
        $this->memo('currentPhpServer', null);
        $this->memo('edge', false);
        $this->app->instance(System::class, $host);
    }

    protected function tearDown(): void
    {
        foreach (['currentWebserver', 'currentPhpServer', 'edge'] as $memo) {
            $this->memo($memo, null);
        }
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_alias_change_the_webserver_refuses_is_put_back_and_refused(): void
    {
        $shop = $this->site('alice', 'shop.test', ['aliases' => ['old.shop.test']]);

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['new.shop.test']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', WebserverConfigRejectedException::CODE)
            ->assertJsonValidationErrors('aliases');

        $this->assertSame(['old.shop.test'], $shop->fresh()?->getAliases());
        $this->assertSame(['rebuild shop.test', 'reload', 'rebuild shop.test'], $this->calls->getArrayCopy());
    }

    public function test_another_change_the_webserver_refuses_is_a_409_that_says_so(): void
    {
        // Force HTTPS needs SSL on (an SSL-off domain is refused with 422 before any webserver change).
        $this->site('alice', 'shop.test', ['ssl_disabled' => false]);

        $this->putJson('/api/projects/alice/domains/shop.test', ['force_https_redirect' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', WebserverConfigRejectedException::CODE)
            ->assertJsonPath('message', (new WebserverConfigRejectedException)->getMessage());
    }

    public function test_a_new_domain_the_webserver_refuses_is_not_kept(): void
    {
        $this->site('alice', 'shop.test');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'second.test', 'type' => 'addon', 'no_ssl' => true])
            ->assertStatus(409)
            ->assertJsonPath('code', WebserverConfigRejectedException::CODE);

        $this->assertNull(Domain::query()->where('domain', 'second.test')->first());
    }

    public function test_an_alias_change_the_projects_own_webserver_refuses_is_put_back_and_answers_without_its_output(): void
    {
        $this->refuse = false;
        $shop = $this->site('alice', 'shop.test', ['aliases' => ['old.shop.test']]);
        $this->renderFails = new DockerErrorException('AH00526: Syntax error on line 3 of /etc/apache2/sites-enabled/shop.test.conf');

        $response = $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['new.shop.test']])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', WebserverConfigRejectedException::CODE);

        $this->assertStringNotContainsString('AH00526', (string) $response->getContent());
        $this->assertSame(['old.shop.test'], $shop->fresh()?->getAliases());
    }

    public function test_a_change_while_the_projects_container_is_not_running_says_so(): void
    {
        $this->refuse = false;
        $this->site('alice', 'shop.test', ['aliases' => ['old.shop.test']]);
        $this->renderFails = new DockerErrorException('Error response from daemon: container alice is not running');

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['new.shop.test']])
            ->assertStatus(503)
            ->assertJsonPath('message', 'container alice is not running');
    }

    public function test_a_change_the_webserver_accepts_is_acknowledged(): void
    {
        $this->refuse = false;
        $this->site('alice', 'shop.test');

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['new.shop.test']])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function site(string $username, string $name, array $details = []): Domain
    {
        $user = User::findByUsername($username) ?? $this->makeUser($username, ['UID' => 1001, 'GID' => 1001, 'template' => 'dind'], $name);
        $domain = $this->makeMainDomain($user, $name);
        $domain->setDetails(['ssl_disabled' => true, ...$details]);
        $domain->save();

        return $domain;
    }

    private function memo(string $name, string|bool|null $value): void
    {
        (new ReflectionProperty(Webserver::class, $name))->setValue(null, $value);
    }

    private function facade(System $system): Webserver
    {
        $calls = $this->calls;
        $refuse = fn (): bool => $this->refuse;
        $renderFails = function (): void {
            $failure = $this->renderFails;
            $this->renderFails = null;
            if ($failure !== null) {
                throw $failure;
            }
        };
        $driver = $this->createStub(WebserverInterface::class);
        $driver->method('addDomain')->willReturnCallback(static function (Domain $domain) use ($calls): void {
            $calls[] = "add {$domain->domain}";
        });
        $driver->method('rebuildDomainConfig')->willReturnCallback(static function (Domain $domain) use ($calls, $renderFails): void {
            $calls[] = "rebuild {$domain->domain}";
            $renderFails();
        });
        $driver->method('deleteDomainConfig')->willReturnCallback(static function (string $name) use ($calls): void {
            $calls[] = "delete {$name}";
        });
        $driver->method('reload')->willReturnCallback(static function () use ($calls, $refuse): void {
            $calls[] = 'reload';
            if ($refuse()) {
                throw new WebserverConfigRejectedException;
            }
        });

        return new class($system, $driver) extends Webserver
        {
            public function __construct(System $system, private WebserverInterface $only)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $this->only;
            }
        };
    }
}
