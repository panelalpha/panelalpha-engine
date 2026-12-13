<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\System;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A domain saved while its project was being deleted outlived it: its name stayed taken, and every other project's
 * rebuild failed on it.
 */
class ProjectDeleteLeftoverDomainTest extends TestCase
{
    use InMemoryDatabase;

    public function test_a_delete_takes_the_domains_added_under_it_before_the_vhosts_are_rebuilt(): void
    {
        $this->bootInMemoryDatabase();
        Queue::fake();
        $this->makeMainDomain($this->makeUser('alice', [], 'shop.test'), 'shop.test');
        $bob = $this->makeUser('bob', [], 'old.test');
        $this->makeMainDomain($bob, 'raced.test');
        $atRebuild = null;
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('rebuildAfterDomainsRemoved')->once()->andReturnUsing(function () use (&$atRebuild): bool {
            $atRebuild = Domain::query()->pluck('domain')->all();

            return true;
        });

        $system->project($bob)->deleteAccountRow($bob);

        $this->assertSame(['shop.test'], $atRebuild);
    }
}
