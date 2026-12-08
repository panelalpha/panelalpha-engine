<?php

namespace Tests\Unit\System\Project\Dind;

use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\Inner\StorageReclaim;
use App\System\Project\Dind\InnerDocker;
use App\System\Project\Dind\ShellOperations;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalRoot;

/**
 * After a step is stopped for disk, the account gets back what
 * the step took. Measured: the killed build's 1.2 GB layer stayed leased and
 * unprunable until the inner daemon restarted.
 */
class StorageReclaimAfterDiskLimitTest extends TestCase
{
    /**
     * @param  list<bool>  $idle  what canAggressivelyReclaim() answers, in turn; the last answer repeats
     * @param  bool  $firstDeploy  whether the account takes a first deploy's stack down
     */
    private function reclaim(array $idle, bool $firstDeploy = false): StorageReclaim
    {
        $calls = new \ArrayObject();
        $dind = $this->createStub(Dind::class);
        $dind->method('takeDownFirstDeployStack')->willReturnCallback(static function () use ($calls, $firstDeploy): bool {
            $calls[] = 'take the first deploy down';

            return $firstDeploy;
        });
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('dind')->willReturn($dind);

        return new class ($inner, $idle, $calls) extends StorageReclaim {
            /** @param list<bool> $idle */
            public function __construct(InnerDocker $inner, private array $idle, public \ArrayObject $calls)
            {
                parent::__construct($inner);
            }

            public function canAggressivelyReclaim(): bool
            {
                return count($this->idle) > 1 ? array_shift($this->idle) : $this->idle[0];
            }

            public function reclaim(bool $emergency): void
            {
                $this->calls[] = 'prune everything' . ($emergency ? ' (emergency)' : '');
            }

            protected function restartEngine(): void
            {
                $this->calls[] = 'restart dockerd';
            }
        };
    }

    public function test_an_idle_account_restarts_its_daemon_before_pruning_everything(): void
    {
        $reclaim = $this->reclaim([true]);

        $reclaim->reclaimAfterDiskLimit();

        $this->assertSame(['restart dockerd', 'prune everything (emergency)'], $reclaim->calls->getArrayCopy());
    }

    /** Measured on 2.4.1: left up, the stack kept 1.8G of images in an account limited to 1.5G after the failure. */
    public function test_a_first_deploy_takes_its_half_started_stack_down_then_prunes_everything(): void
    {
        $reclaim = $this->reclaim([false, true], firstDeploy: true);

        $reclaim->reclaimAfterDiskLimit();

        $this->assertSame(
            ['take the first deploy down', 'restart dockerd', 'prune everything (emergency)'],
            $reclaim->calls->getArrayCopy()
        );
    }

    public function test_a_first_deploy_whose_containers_outlive_the_down_keeps_its_daemon(): void
    {
        $reclaim = $this->reclaim([false], firstDeploy: true);

        $reclaim->reclaimAfterDiskLimit();

        $this->assertSame(['take the first deploy down'], $reclaim->calls->getArrayCopy());
    }

    public function test_a_redeploys_running_app_keeps_its_daemon_and_its_images(): void
    {
        $asked = [];
        $system = $this->createStub(System::class);
        $system->method('exec')->willReturnCallback(function (string|array $cmd) use (&$asked): string {
            $asked[] = (string) LocalRoot::action((array) $cmd);

            return '';
        });
        $dind = $this->createStub(Dind::class);
        $dind->method('composeFilePath')->willReturn('/home/u/docker-compose.yml');
        $dind->method('system')->willReturn($system);
        $dind->method('username')->willReturn('disk-limit-test');
        $dind->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('accountDaemon')->willReturnCallback(fn (): AccountDaemon => new AccountDaemon($dind));
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('dind')->willReturn($dind);

        $reclaim = new class ($inner) extends StorageReclaim {
            public bool $restarted = false;

            public function canAggressivelyReclaim(): bool
            {
                return false;
            }

            protected function restartEngine(): void
            {
                $this->restarted = true;
            }
        };

        $reclaim->reclaimAfterDiskLimit();

        $this->assertSame(['account-docker.pruneBuildCache', 'account-docker.pruneImages'], $asked);
        $this->assertFalse($reclaim->restarted);
    }
}
