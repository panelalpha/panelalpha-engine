<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProblemException;
use App\Http\Middleware\Authenticate;
use App\Lib\Domains\DomainSetLock;
use App\Lib\Domains\MainDomainSwitch;
use App\Lib\Domains\NewDomain;
use App\Lib\Ssl\CertificateOrderLock;
use App\Models\Domain;
use App\Models\User;
use App\System\Services\Webserver;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A domain delete removes the vhost before the row, which takes seconds on a host. The delete, a domain create and a
 * main-domain switch take one lock per project and read what they check again under it, so neither a subdomain nor
 * the main domain can end up under the deleted name.
 */
class DomainDeleteRaceTest extends TestCase
{
    use InMemoryDatabase;

    private const PARENT = 'blog.test';

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $this->alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
        Domain::create([
            'user_id' => $this->alice->id,
            'domain' => self::PARENT,
            'type' => 'addon',
            'details' => NewDomain::details(self::PARENT, false, []),
        ]);
    }

    protected function tearDown(): void
    {
        Cache::lock('project-domains:'.$this->alice->id)->forceRelease();
        Cache::lock(CertificateOrderLock::key(self::PARENT))->forceRelease();
        Cache::lock('certificate-order-delete-lock:'.self::PARENT)->forceRelease();
        Cache::forget(CertificateOrderLock::deleteKey(self::PARENT));
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_a_subdomain_created_while_its_parent_is_deleted_is_refused_and_leaves_no_orphan(): void
    {
        $during = $this->whileTheParentIsBeingDeleted(fn (): TestResponse => $this->postJson('/api/projects/alice/domains', [
            'domain' => 'a.'.self::PARENT,
            'type' => 'sub',
            'parent_domain' => self::PARENT,
        ]));

        $this->deleteJson('/api/projects/alice/domains/'.self::PARENT)->assertOk();

        $this->assertNotNull($during(), 'the create came in while the delete ran');
        $during()->assertStatus(409)->assertJsonPath('problems.0.code', 'domain_change_running');
        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all(), 'neither the parent nor a subdomain under it is left');
    }

    public function test_a_switch_to_the_domain_being_deleted_is_refused_and_the_main_domain_stays(): void
    {
        $during = $this->whileTheParentIsBeingDeleted(fn (): TestResponse => $this->putJson('/api/projects/alice/domains/'.self::PARENT, ['main' => true]));

        $this->deleteJson('/api/projects/alice/domains/'.self::PARENT)->assertOk();

        $this->assertNotNull($during(), 'the switch came in while the delete ran');
        $during()->assertStatus(409)->assertJsonPath('problems.0.code', 'domain_change_running');
        $this->assertSame('shop.test', $this->alice->fresh()?->domain);
        $this->assertSame(['shop.test'], Domain::query()->where('type', 'main')->pluck('domain')->all());
    }

    /** An alias update beside a delete rebuilt the front vhost after the delete removed it, so the name stayed claimed. */
    public function test_an_alias_update_while_the_domain_is_deleted_is_refused_and_leaves_nothing(): void
    {
        $during = $this->whileTheParentIsBeingDeleted(fn (): TestResponse => $this->putJson('/api/projects/alice/domains/'.self::PARENT, [
            'aliases' => ['r1.'.self::PARENT],
        ]));

        $this->deleteJson('/api/projects/alice/domains/'.self::PARENT)->assertOk();

        $this->assertNotNull($during(), 'the update came in while the delete ran');
        $during()->assertStatus(409)->assertJsonPath('problems.0.code', DomainSetLock::CODE);
        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
    }

    /**
     * A save of a domain waits for the one before it, or is refused untouched, so a waiting save never renders its
     * older redirect target over the newer stored one.
     */
    public function test_a_save_while_another_change_of_the_domains_runs_is_refused_and_stores_nothing(): void
    {
        $running = Cache::lock(DomainSetLock::key($this->alice), DomainSetLock::SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/projects/alice/domains/'.self::PARENT, ['redirect_enabled' => true, 'redirect_url' => 'https://x4-b.example/'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', DomainSetLock::CODE);
        } finally {
            $running->release();
        }

        $this->assertNull(Domain::query()->where('domain', self::PARENT)->firstOrFail()->getRedirectUrl());
    }

    /**
     * An addon's row and vhost were made outside the lock a delete holds: a delete of the same name in that window
     * removed the row, and the create then wrote a vhost that went on serving with no row.
     */
    public function test_an_addon_created_while_a_domain_change_runs_is_refused_and_adds_nothing(): void
    {
        $running = Cache::lock(DomainSetLock::key($this->alice), DomainSetLock::SECONDS);
        $this->assertTrue($running->get());

        $this->postJson('/api/projects/alice/domains', ['domain' => 'new.test', 'type' => 'addon'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', DomainSetLock::CODE);

        $this->assertFalse(Domain::query()->where('domain', 'new.test')->exists());
    }

    /** The delete read the domain as an addon; a switch made before it took the lock made it the main one. */
    public function test_a_delete_of_a_domain_made_main_after_it_was_read_is_refused(): void
    {
        $switched = false;
        DB::listen(function (QueryExecuted $query) use (&$switched): void {
            if ($switched || ! str_contains($query->sql, 'from "domains"') || ! in_array(self::PARENT, $query->bindings, true)) {
                return;
            }
            $switched = true;
            MainDomainSwitch::apply($this->alice->fresh(), Domain::query()->where('domain', self::PARENT)->firstOrFail());
        });

        $this->deleteJson('/api/projects/alice/domains/'.self::PARENT)
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Cannot delete the main domain: change the project\'s main domain instead.');

        $this->assertTrue($switched, 'the switch ran after the delete read the domain');
        $this->assertSame(self::PARENT, $this->alice->fresh()?->domain);
        $this->assertTrue(Domain::query()->where('domain', self::PARENT)->exists(), 'the main domain was not deleted');
    }

    /** A save of a row deleted since it was read writes nothing; the switch must not report it done. */
    public function test_a_switch_to_a_domain_deleted_after_it_was_read_changes_nothing(): void
    {
        $domain = Domain::query()->where('domain', self::PARENT)->firstOrFail();
        Domain::query()->whereKey($domain->id)->delete();

        try {
            MainDomainSwitch::apply($this->alice, $domain);
            $this->fail('the switch to a deleted domain reported success');
        } catch (ProblemException $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('domain_not_found', $e->problems[0]['code']);
        }

        $this->assertSame('shop.test', $this->alice->fresh()?->domain);
        $this->assertSame(['shop.test'], Domain::query()->where('type', 'main')->pluck('domain')->all());
    }

    /**
     * Runs $request once, at the point the delete of the parent holds its locks and starts removing the vhost.
     *
     * @param  callable(): TestResponse<\Symfony\Component\HttpFoundation\Response>  $request
     * @return callable(): ?TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function whileTheParentIsBeingDeleted(callable $request): callable
    {
        $response = null;
        Event::listen(WritingKey::class, function (WritingKey $event) use (&$response, $request): void {
            if ($response === null && $event->key === CertificateOrderLock::deleteKey(self::PARENT)) {
                $response = $request();
            }
        });

        return static function () use (&$response): ?TestResponse {
            return $response;
        };
    }
}
