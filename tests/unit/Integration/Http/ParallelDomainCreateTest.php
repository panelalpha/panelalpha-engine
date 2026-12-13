<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * Two creates of one name sent together, to one project or to two, leave one row: the create lock is per project, so
 * the name is checked again under one engine-wide lock just before the insert.
 */
class ParallelDomainCreateTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->broker = new ScriptedBroker;
        $this->alice = $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
        $this->bob = $this->makeUser('bob', ['template' => 'default', 'UID' => 1002, 'GID' => 1002], 'bob.test');
        $this->makeMainDomain($this->bob, 'bob.test');
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    /**
     * The other create (bob's, the same name) inserts its row right after this one's first name check, which is the
     * window two parallel requests hit.
     */
    public function test_a_name_another_project_added_after_the_first_check_is_refused_without_a_second_row(): void
    {
        $inserted = false;
        DB::listen(function (QueryExecuted $query) use (&$inserted): void {
            if ($inserted || ! str_contains($query->sql, 'from "domains"') || ! in_array('race.test', $query->bindings, true)) {
                return;
            }
            $inserted = true;
            Domain::create(['user_id' => $this->bob->id, 'domain' => 'race.test', 'type' => 'addon', 'details' => NewDomain::details('race.test', false, [])]);
        });

        $this->postJson('/api/projects/alice/domains', ['domain' => 'race.test', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Domain already exists.');

        $this->assertTrue($inserted, 'the other create ran in the window');
        $this->assertSame([$this->bob->id], Domain::query()->where('domain', 'race.test')->pluck('user_id')->all());
    }

    public function test_a_create_that_cannot_get_the_names_lock_is_answered_409_and_adds_nothing(): void
    {
        $running = Cache::lock(NewDomain::NAMES_LOCK, NewDomain::NAMES_LOCK_SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->postJson('/api/projects/alice/domains', ['domain' => 'two.test', 'type' => 'addon'])
                ->assertStatus(409)
                ->assertExactJson([
                    'message' => 'Another domain is being added on this server; try again.',
                    'error_type' => 'create_in_progress',
                ]);
        } finally {
            $running->release();
        }

        $this->assertSame(0, Domain::query()->where('domain', 'two.test')->count());
        $this->assertSame([], $this->broker->requests(), 'nothing was asked of the host');
        $this->assertTrue(Cache::lock(NewDomain::NAMES_LOCK, 1)->get(), 'a refused create leaves the names lock free');
    }
}
