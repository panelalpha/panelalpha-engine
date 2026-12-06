<?php

namespace Tests\Unit\System\Project\Dind;

use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\ProjectBuildCaches;
use App\System\Project\Dind\ShellOperations;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Container projects' own BuildKit caches under /home: twenty of them held ~30 GB on a 60 GB server and the next
 * deploy was refused for disk, because nothing pruned them while the projects existed.
 */
class ProjectBuildCachesTest extends TestCase
{
    private const GIB = 1073741824;

    /** @var list<string> every account-docker action asked, as "<account> <action> <values>" */
    private array $asked = [];

    /** @var array<string, int> bytes each account's next prune frees */
    private array $frees = [];

    /** @var list<string> accounts whose daemon does not answer */
    private array $down = [];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_the_cap_reads_a_size_and_can_be_turned_off(): void
    {
        $this->assertSame(2 * self::GIB, ProjectBuildCaches::capFrom(''));
        $this->assertSame(2 * self::GIB, ProjectBuildCaches::capFrom(null));
        $this->assertSame(5 * self::GIB, ProjectBuildCaches::capFrom('5G'));
        $this->assertSame(2 * self::GIB, ProjectBuildCaches::capFrom('lots'), 'an unreadable value is the default, not off');
        foreach (['off', '0', 'none', 'false', 'OFF'] as $off) {
            $this->assertNull(ProjectBuildCaches::capFrom($off), $off);
        }
    }

    public function test_after_a_deploy_the_project_keeps_its_most_recent_cache_up_to_the_cap(): void
    {
        $this->frees = ['alice' => 3 * self::GIB];

        ProjectBuildCaches::trimAfterDeploy($this->project('alice'), 2 * self::GIB);

        $this->assertSame(['alice pruneBuildCacheAbove 2147483648'], $this->asked);
    }

    public function test_with_the_cap_off_a_deploy_prunes_nothing(): void
    {
        ProjectBuildCaches::trimAfterDeploy($this->project('alice'), null);

        $this->assertSame([], $this->asked);
    }

    public function test_a_daemon_that_does_not_answer_leaves_the_deploy_alone(): void
    {
        $this->down = ['alice'];

        ProjectBuildCaches::trimAfterDeploy($this->project('alice'), 2 * self::GIB);

        $this->assertSame(['alice pruneBuildCacheAbove 2147483648'], $this->asked);
    }

    public function test_reclaiming_takes_every_project_down_to_the_cap_before_any_whole_cache(): void
    {
        $this->frees = ['alice' => 100, 'bob' => 200, 'carol' => 300];
        $projects = [$this->project('alice'), $this->project('bob'), $this->project('carol')];

        $freed = ProjectBuildCaches::reclaim($projects, 2 * self::GIB, fn () => false, function (): void {});

        $this->assertSame([
            'alice pruneBuildCacheAbove 2147483648',
            'bob pruneBuildCacheAbove 2147483648',
            'carol pruneBuildCacheAbove 2147483648',
            'alice pruneBuildCache',
            'bob pruneBuildCache',
            'carol pruneBuildCache',
        ], $this->asked);
        $this->assertSame(1200, $freed);
    }

    public function test_reclaiming_stops_as_soon_as_enough_is_free_and_passes_over_a_daemon_that_is_down(): void
    {
        $this->frees = ['alice' => 100, 'bob' => 200, 'carol' => 300];
        $this->down = ['alice'];
        $projects = [$this->project('alice'), $this->project('bob'), $this->project('carol')];
        $reports = [];

        $freed = ProjectBuildCaches::reclaim(
            $projects,
            2 * self::GIB,
            fn () => count($this->asked) >= 2,
            function (string $line) use (&$reports): void {
                $reports[] = $line;
            },
        );

        $this->assertSame(['alice pruneBuildCacheAbove 2147483648', 'bob pruneBuildCacheAbove 2147483648'], $this->asked);
        $this->assertSame(200, $freed);
        $this->assertCount(1, $reports);
        $this->assertStringStartsWith("Could not prune the build cache of 'alice'", $reports[0]);
    }

    public function test_with_the_cap_off_reclaiming_goes_straight_to_whole_caches(): void
    {
        ProjectBuildCaches::reclaim([$this->project('alice')], null, fn () => false, function (): void {});

        $this->assertSame(['alice pruneBuildCache'], $this->asked);
    }

    public function test_the_freed_bytes_are_read_from_the_prune_answer(): void
    {
        $this->assertSame(4096, AccountDaemon::reclaimedBytes("Total reclaimed space: 4096B\n"));
        $this->assertSame(0, AccountDaemon::reclaimedBytes(''));
    }

    private function project(string $username): Dind
    {
        $test = $this;
        $system = new class ($test) extends System {
            public function __construct(private ProjectBuildCachesTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return $this->test->answer(is_array($cmd) ? $cmd : [$cmd]);
            }
        };
        $dind = Mockery::mock(Dind::class);
        $dind->shouldReceive('username')->andReturn($username);
        $dind->shouldReceive('system')->andReturn($system);
        $dind->shouldReceive('shell')->andReturn(new ShellOperations($dind));
        $dind->shouldReceive('accountDaemon')->andReturn(new AccountDaemon($dind));

        return $dind;
    }

    /** @param list<string> $argv */
    public function answer(array $argv): string
    {
        // ["/usr/local/lib/panelalpha/pa-root", "account-docker.<action>", "--", <account>, ...values]
        $this->assertSame('account-docker', explode('.', (string) ($argv[1] ?? ''))[0], implode(' ', $argv));
        $action = explode('.', (string) $argv[1])[1];
        $values = array_values(array_slice($argv, 3));
        $account = (string) array_shift($values);
        $this->asked[] = trim("{$account} {$action} ".implode(' ', $values));
        if (in_array($account, $this->down, true)) {
            throw new \RuntimeException('Cannot connect to the Docker daemon');
        }

        return 'Total reclaimed space: '.($this->frees[$account] ?? 0)."B\n";
    }
}
