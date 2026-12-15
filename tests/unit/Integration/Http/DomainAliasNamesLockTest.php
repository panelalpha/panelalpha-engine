<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * An alias change is checked and saved under the engine-wide names lock a domain create holds: the domain set lock is
 * per project, so two projects writing the same alias at once both passed the check.
 */
class DomainAliasNamesLockTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->broker = new ScriptedBroker;
        $alice = $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->shop = $this->makeMainDomain($alice, 'shop.test');
        $this->shop->addAlias('old.shop.test');
        $this->shop->save();
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_an_alias_change_waiting_on_the_names_lock_is_answered_409_and_writes_nothing(): void
    {
        $running = Cache::lock(NewDomain::NAMES_LOCK, NewDomain::NAMES_LOCK_SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['x.example.com']])
                ->assertStatus(409)
                ->assertJsonPath('error_type', 'create_in_progress');
        } finally {
            $running->release();
        }

        $this->assertSame(['old.shop.test'], $this->shop->fresh()?->getAliases());
        $this->assertSame([], $this->broker->requests(), 'nothing was asked of the host');
        $this->assertTrue(Cache::lock(NewDomain::NAMES_LOCK, 1)->get(), 'a refused change leaves the names lock free');
    }
}
