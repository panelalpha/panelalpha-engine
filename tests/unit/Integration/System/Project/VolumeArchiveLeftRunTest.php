<?php

namespace Tests\Integration\System\Project;

use App\System;
use App\System\Project\Dind\VolumeArchive;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\Support\VolumeArchiveTimeoutFixtures;

/**
 * A tar container of a backup or a restore outlives the worker that started it; before what the dead run left is put
 * back, the account's daemon is asked for it, it is given its grace to end, and whatever still runs is removed.
 */
class VolumeArchiveLeftRunTest extends TestCase
{
    use VolumeArchiveTimeoutFixtures;

    private const string LISTED = 'account-docker.listContainers';

    private const string REMOVED = 'account-docker.removeContainers';

    public function test_a_tar_container_still_running_after_its_grace_is_removed(): void
    {
        $asked = [];
        $daemon = $this->daemonRunning([['tar-restore'], ['tar-restore']], $asked);

        (new VolumeArchive($this->standInDind($daemon)))->stopLeftRuns(0);

        $this->assertSame([self::LISTED, self::REMOVED], array_column($asked, 0));
        $this->assertContains('com.panelalpha.engine=run', $asked[0][1], 'only the containers the broker runs once are asked for');
        $this->assertNotContains('all', $asked[0][1], 'only running ones');
        $this->assertSame(['test', 'force', '', 'tar-restore'], $asked[1][1]);
    }

    /** One stopped while it moves a volume's entries aside would leave the rest to the rollback, which discards them. */
    public function test_a_tar_container_that_ends_within_its_grace_is_left_to_end(): void
    {
        $asked = [];
        $daemon = $this->daemonRunning([['tar-restore'], []], $asked);

        (new VolumeArchive($this->standInDind($daemon)))->stopLeftRuns(30);

        $this->assertSame([self::LISTED, self::LISTED], array_column($asked, 0));
    }

    public function test_with_no_tar_container_running_nothing_is_removed(): void
    {
        $asked = [];
        $daemon = $this->daemonRunning([[]], $asked);

        (new VolumeArchive($this->standInDind($daemon)))->stopLeftRuns(30);

        $this->assertSame([self::LISTED], array_column($asked, 0));
    }

    /**
     * An account daemon that lists, at each ask, the next of $listings as its running tar containers; the last holds.
     *
     * @param  list<list<string>>  $listings
     * @param  list<array{0: string, 1: list<string>}>  $asked
     */
    private function daemonRunning(array $listings, array &$asked): System
    {
        return new class ($listings, $asked) extends System {
            /**
             * @param  list<list<string>>  $listings
             * @param  list<array{0: string, 1: list<string>}>  $asked
             */
            public function __construct(private array $listings, private array &$asked) {}

            public function engineDirPath(): string
            {
                return sys_get_temp_dir();
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $argv = (array) $cmd;
                $action = (string) LocalRoot::action($argv);
                $this->asked[] = [$action, LocalRoot::values($argv)];
                if ($action !== 'account-docker.listContainers') {
                    return '';
                }
                $running = count($this->listings) > 1 ? array_shift($this->listings) : $this->listings[0];

                return (string) json_encode(array_map(static fn (string $id): array => ['Id' => $id], $running));
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::ok();
            }
        };
    }
}
