<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Integrations\Statistics\Statistics;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Integration\Integrations\Statistics\FakeStatistics;
use Tests\Integration\System\Webserver\WebserverHostDouble;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * An alias written to one project's domain while another project creates a domain of the same name: the name ends up
 * on one domain only, and the losing request is told why instead of a bare 500.
 */
class DomainAliasNameRaceTest extends TestCase
{
    use InMemoryDatabase;

    private const NAME = 'race.test';

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        $this->app->instance(Statistics::class, new FakeStatistics);
        $host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $host->webserver = $this->webserver($host);
        $this->memo('currentWebserver', 'nginx-proxy');
        $this->memo('currentPhpServer', null);
        $this->memo('edge', false);
        $this->app->instance(System::class, $host);
        $this->alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
        $this->bob = $this->makeUser('bob', ['template' => 'dind', 'UID' => 1002, 'GID' => 1002], 'bob.test');
        $this->makeMainDomain($this->bob, 'bob.test');
    }

    protected function tearDown(): void
    {
        Cache::lock(NewDomain::NAMES_LOCK)->forceRelease();
        foreach (['currentWebserver', 'currentPhpServer', 'edge'] as $memo) {
            $this->memo($memo, null);
        }
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /**
     * Bob's create of the name lands after alice's alias passed every check and before it is saved, the window two
     * parallel requests hit. Both used to succeed, and the alias vhost then served bob's new domain.
     */
    public function test_a_create_of_the_name_while_the_alias_is_saved_leaves_the_name_on_one_domain(): void
    {
        $create = null;
        Domain::saving(function (Domain $domain) use (&$create): void {
            if ($create === null && $domain->domain === 'shop.test' && in_array(self::NAME, $domain->getAliases(), true)) {
                $create = $this->postJson('/api/projects/bob/domains', ['domain' => self::NAME, 'type' => 'addon', 'no_ssl' => true]);
            }
        });

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [self::NAME]])->assertOk();

        $this->assertInstanceOf(TestResponse::class, $create, 'the create ran in the window');
        $create->assertStatus(409)->assertJsonPath('error_type', 'create_in_progress');
        $this->assertSame(['shop.test'], $this->holders(self::NAME));
    }

    public function test_an_alias_write_waits_for_the_names_lock_a_create_holds(): void
    {
        $running = Cache::lock(NewDomain::NAMES_LOCK, NewDomain::NAMES_LOCK_SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [self::NAME]])
                ->assertStatus(409)
                ->assertJsonPath('error_type', 'create_in_progress');
        } finally {
            $running->release();
        }

        $this->assertSame([], Domain::query()->where('domain', 'shop.test')->firstOrFail()->getAliases());
        $this->assertTrue(Cache::lock(NewDomain::NAMES_LOCK, 1)->get(), 'a refused alias write leaves the names lock free');
    }

    /** A change that does not touch the aliases does not wait for domain creates on other projects. */
    public function test_a_change_without_aliases_does_not_take_the_names_lock(): void
    {
        $running = Cache::lock(NewDomain::NAMES_LOCK, NewDomain::NAMES_LOCK_SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://elsewhere.test/'])
                ->assertOk();
        } finally {
            $running->release();
        }
    }

    /**
     * A tunnel of the name is created by another project after the alias was checked: the second check refuses it,
     * which used to be an uncaught exception and a bare 500.
     */
    public function test_a_tunnel_of_the_name_made_after_the_check_is_a_422_naming_the_alias(): void
    {
        $tunnelled = false;
        DB::listen(function (QueryExecuted $query) use (&$tunnelled): void {
            if ($tunnelled || ! str_contains($query->sql, 'from "tunnels"') || ! in_array(self::NAME, $query->bindings, true)) {
                return;
            }
            $tunnelled = true;
            Tunnel::create([
                'domain_id' => Domain::query()->where('domain', 'bob.test')->value('id'),
                'user_id' => $this->bob->id,
                'provider' => Tunnel::PROVIDER_CLOUDFLARE,
                'hostname' => self::NAME,
            ]);
        });

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [self::NAME]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Domain alias '.self::NAME.' is not available');

        $this->assertTrue($tunnelled, 'the tunnel was made between the two checks');
        $this->assertSame([], Domain::query()->where('domain', 'shop.test')->firstOrFail()->getAliases());
    }

    /** @return list<string> the domains that hold $name as their own name or as an alias */
    private function holders(string $name): array
    {
        /** @var list<string> */
        return Domain::query()->orderBy('domain')->get()
            ->filter(static fn (Domain $domain): bool => $domain->domain === $name || in_array($name, $domain->getAliases(), true))
            ->pluck('domain')
            ->values()
            ->all();
    }

    private function memo(string $name, string|bool|null $value): void
    {
        (new \ReflectionProperty(Webserver::class, $name))->setValue(null, $value);
    }

    /** A webserver that accepts every vhost and reload, so the requests here get past the host. */
    private function webserver(System $system): Webserver
    {
        $driver = $this->createStub(WebserverInterface::class);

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
