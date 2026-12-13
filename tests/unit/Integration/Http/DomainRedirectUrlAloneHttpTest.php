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
 * `PUT /projects/{project}/domains/{domain}` with `redirect_url` and no `redirect_enabled`: the target of a redirect
 * that is on changes, and a domain that does not redirect refuses it.
 */
class DomainRedirectUrlAloneHttpTest extends TestCase
{
    use InMemoryDatabase;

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

    public function test_a_url_sent_alone_changes_the_target_of_a_redirect_that_is_on(): void
    {
        $shop = $this->site(['redirect_enabled' => true, 'redirect_url' => 'https://example.com/first?a=1']);

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_url' => 'https://example.org/second'])
            ->assertOk()
            ->assertJsonPath('data.details.redirect_url', 'https://example.org/second');

        $this->assertTrue((bool) $shop->fresh()?->redirectEnabled());
        $this->assertSame('https://example.org/second', $shop->fresh()?->getRedirectUrl());
        $this->assertContains('rebuild shop.test', $this->calls->getArrayCopy(), 'the vhost serves the new target');
    }

    public function test_a_url_sent_alone_is_held_to_the_same_rules(): void
    {
        $shop = $this->site(['redirect_enabled' => true, 'redirect_url' => 'https://example.com/first']);

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_url' => 'https://shop.test/loop'])
            ->assertStatus(422)
            ->assertJsonPath('errors.redirect_url.0', 'The domain cannot redirect to itself (shop.test or one of its aliases): every request would be redirected again.');

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_url' => null])
            ->assertStatus(422)
            ->assertJsonPath('errors.redirect_url.0', 'Enter the URL to redirect the domain to, or send `redirect_enabled: false` to turn the redirect off.');

        $this->assertSame('https://example.com/first', $shop->fresh()?->getRedirectUrl());
        $this->assertSame([], $this->calls->getArrayCopy(), 'nothing was rebuilt');
    }

    public function test_a_url_sent_alone_to_a_domain_that_does_not_redirect_is_refused(): void
    {
        $shop = $this->site();

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_url' => 'https://example.org/second'])
            ->assertStatus(422)
            ->assertJsonPath('errors.redirect_url.0', 'shop.test does not redirect: send `redirect_enabled: true` with the URL to turn the redirect on.');

        $this->assertFalse((bool) $shop->fresh()?->redirectEnabled());
        $this->assertSame([], $this->calls->getArrayCopy(), 'nothing was rebuilt');
    }

    /** Guard: the form's full body (the flag next to the URL) and an empty URL on a plain domain work as before. */
    public function test_the_flag_with_the_url_and_an_empty_url_on_a_plain_domain_still_work(): void
    {
        $shop = $this->site();

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_url' => null])->assertOk();
        $this->assertFalse((bool) $shop->fresh()?->redirectEnabled());

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://example.org/second'])
            ->assertOk();
        $this->assertSame('https://example.org/second', $shop->fresh()?->getRedirectUrl());

        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => false, 'redirect_url' => 'https://example.org/second'])
            ->assertOk();
        $this->assertFalse((bool) $shop->fresh()?->redirectEnabled());
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function site(array $details = []): Domain
    {
        $user = User::findByUsername('alice') ?? $this->makeUser('alice', ['UID' => 1001, 'GID' => 1001, 'template' => 'dind'], 'shop.test');
        $domain = $this->makeMainDomain($user, 'shop.test');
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
        $driver = $this->createStub(WebserverInterface::class);
        $driver->method('addDomain')->willReturnCallback(static function (Domain $domain) use ($calls): void {
            $calls[] = "add {$domain->domain}";
        });
        $driver->method('rebuildDomainConfig')->willReturnCallback(static function (Domain $domain) use ($calls): void {
            $calls[] = "rebuild {$domain->domain}";
        });
        $driver->method('deleteDomainConfig')->willReturnCallback(static function (string $name) use ($calls): void {
            $calls[] = "delete {$name}";
        });
        $driver->method('reload')->willReturnCallback(static function () use ($calls): void {
            $calls[] = 'reload';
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
