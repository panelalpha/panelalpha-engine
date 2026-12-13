<?php

namespace Tests\Integration\System;

use App\Exceptions\DockerErrorException;
use App\Jobs\RebuildDomainConfigs;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

// Deleting a project must not depend on sites-http being up, nor write the other projects' vhosts again.
class ProjectDeleteWithProxyDownTest extends TestCase
{
    /** @param list<string> $calls */
    private function user(array &$calls): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'goneapp';
        $user->shouldReceive('hasGitProject')->andReturn(false);
        $user->shouldReceive('getTemplate')->andReturn('default');
        $user->shouldReceive('delete')->once()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'row';

            return true;
        });

        return $user;
    }

    public function test_the_row_goes_before_the_proxy_rebuild(): void
    {
        $calls = [];
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldNotReceive('rebuildDomains');
        $system->shouldReceive('rebuildAfterDomainsRemoved')->once()->andReturnUsing(function () use (&$calls) {
            $calls[] = 'rebuild';

            return true;
        });
        $user = $this->user($calls);

        $system->project($user)->deleteAccountRow($user);

        $this->assertSame(['row', 'rebuild'], $calls);
    }

    public function test_a_proxy_that_is_down_defers_and_the_row_is_still_deleted(): void
    {
        $calls = [];
        $system = Mockery::mock(System::class)->makePartial();
        // System::rebuildAfterDomainsRemoved() answers false when it had to defer the reload.
        $system->shouldNotReceive('rebuildDomains');
        $system->shouldReceive('rebuildAfterDomainsRemoved')->once()->andReturn(false);
        $user = $this->user($calls);

        $system->project($user)->deleteAccountRow($user);

        $this->assertSame(['row'], $calls);
    }

    public function test_a_failing_rebuild_does_not_fail_the_delete(): void
    {
        Queue::fake();
        $calls = [];
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldNotReceive('rebuildDomains');
        $system->shouldReceive('rebuildAfterDomainsRemoved')->once()->andThrow(
            new DockerErrorException('Error response from daemon: Container d6e7 is restarting, wait until the container is running')
        );
        $user = $this->user($calls);

        $system->project($user)->deleteAccountRow($user);

        $this->assertSame(['row'], $calls);
    }

    /**
     * An Engine restart under a delete can leave the vhosts removed on disk and the proxy not reloaded,
     * so the rebuild is queued again, a little later.
     */
    public function test_a_failing_rebuild_is_queued_again_so_the_deleted_domain_leaves_the_proxy(): void
    {
        Queue::fake();
        $calls = [];
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('rebuildAfterDomainsRemoved')->once()->andThrow(
            new DockerErrorException('Error response from daemon: Container d6e7 is restarting, wait until the container is running')
        );
        $user = $this->user($calls);

        $system->project($user)->deleteAccountRow($user);

        $this->assertSame(['row'], $calls);
        Queue::assertPushed(RebuildDomainConfigs::class, 1);
        Queue::assertPushed(RebuildDomainConfigs::class, static fn (RebuildDomainConfigs $job): bool => $job->delay !== null);
    }

    public function test_a_rebuild_that_ran_queues_nothing(): void
    {
        Queue::fake();
        $calls = [];
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('rebuildAfterDomainsRemoved')->once()->andReturn(true);
        $user = $this->user($calls);

        $system->project($user)->deleteAccountRow($user);

        Queue::assertNotPushed(RebuildDomainConfigs::class);
    }
}
