<?php

namespace Tests\Integration\System\Project\Dind;

use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\HostDiskGuard;
use App\System\Project\Dind\ShellOperations;
use Mockery;
use Tests\Support\HostCommand;
use Tests\TestCase;

/**
 * Before a deploy is refused for host disk, what no running application needs goes: the host's build cache, then the
 * container projects' own build caches under /home, the deploying project's last. Twenty projects' caches had filled a
 * 60 GB server, and `docker builder prune -af` in each freed 17 GB a refused deploy then used.
 */
class HostDiskReclaimTest extends TestCase
{
    private const MB = 1048576;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_project_build_caches_are_pruned_until_the_deploy_fits_and_then_it_goes_ahead(): void
    {
        config(['deploy.project_build_cache_max' => '2G']);
        // 1.5G free on /home under a 3G minimum; each project's cap prune frees 1G.
        $host = $this->host(['/var/lib/docker' => 50000, '/home' => 1536], ['bob' => 1024, 'carol' => 1024, 'alice' => 1024]);
        $guard = new HostDiskGuard($host, 3072 * self::MB);
        $lines = [];

        $refusal = $guard->refusalAfterReclaim(
            null,
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            [$this->project($host, 'bob'), $this->project($host, 'carol'), $this->project($host, 'alice')],
        );

        $this->assertNull($refusal, 'enough was freed for the deploy');
        $this->assertSame(['bob pruneBuildCacheAbove 2147483648', 'carol pruneBuildCacheAbove 2147483648'], $host->pruned, 'it stops once enough is free');
        $this->assertSame('The engine host has 1.5G free on /home, below the 3G a deploy needs; pruning build caches first.', $lines[0]);
        $this->assertSame("Pruned 2G of container projects' build cache.", end($lines));
    }

    public function test_a_short_docker_root_prunes_the_host_build_cache_first(): void
    {
        $host = $this->host(['/var/lib/docker' => 1000, '/home' => 50000], [], hostFrees: 4096);

        $refusal = (new HostDiskGuard($host, 3072 * self::MB))->refusalAfterReclaim(null, function (): void {}, []);

        $this->assertNull($refusal);
        $this->assertSame(['host pruneBuildCacheUntilFree 3221225472'], $host->pruned);
    }

    public function test_the_deploy_is_still_refused_when_pruning_cannot_free_enough(): void
    {
        config(['deploy.project_build_cache_max' => '2G']);
        $host = $this->host(['/var/lib/docker' => 50000, '/home' => 100], ['bob' => 10]);

        $refusal = (new HostDiskGuard($host, 3072 * self::MB))->refusalAfterReclaim(null, function (): void {}, [$this->project($host, 'bob')]);

        $this->assertNotNull($refusal);
        $this->assertStringStartsWith('Deploy refused before it started', $refusal->getMessage());
        $this->assertSame(['bob pruneBuildCacheAbove 2147483648', 'bob pruneBuildCache'], $host->pruned, 'down to the cap, then whole');
    }

    public function test_a_host_with_room_prunes_nothing(): void
    {
        $host = $this->host(['/var/lib/docker' => 50000, '/home' => 50000], ['bob' => 10]);

        $this->assertNull((new HostDiskGuard($host, 3072 * self::MB))->refusalAfterReclaim(null, function (): void {}, [$this->project($host, 'bob')]));
        $this->assertSame([], $host->pruned);
    }

    /**
     * @param  array<string, int>  $freeMb  free space per path
     * @param  array<string, int>  $projectFreesMb  what one prune of each account's cache frees on /home
     */
    private function host(array $freeMb, array $projectFreesMb, int $hostFrees = 0): System
    {
        return new class ($freeMb, $projectFreesMb, $hostFrees) extends System {
            /** @var list<string> */
            public array $pruned = [];

            /**
             * @param  array<string, int>  $freeMb
             * @param  array<string, int>  $projectFreesMb
             */
            public function __construct(private array $freeMb, private array $projectFreesMb, private int $hostFrees) {}

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);
                $path = is_array($cmd) ? (string) end($cmd) : '';

                return "Filesystem 1024-blocks Used Available Capacity Mounted on\n"
                    .'/dev/sda1 157286400 1000 '.(($this->freeMb[$path] ?? 0) * 1024)." 30% {$path}\n";
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                [$area, $action] = explode('.', (string) $argv[1]);
                if ($area === 'docker') {
                    $this->pruned[] = "host {$action} ".$argv[3];
                    $this->freeMb['/var/lib/docker'] += $this->hostFrees;

                    return "Total:\t{$this->hostFrees}MB\n";
                }
                $account = (string) $argv[3];
                $this->pruned[] = trim("{$account} {$action} ".implode(' ', array_slice($argv, 4)));
                $freed = $this->projectFreesMb[$account] ?? 0;
                $this->freeMb['/home'] += $freed;

                return 'Total reclaimed space: '.($freed * 1048576)."B\n";
            }
        };
    }

    private function project(System $host, string $username): Dind
    {
        $dind = Mockery::mock(Dind::class);
        $dind->shouldReceive('username')->andReturn($username);
        $dind->shouldReceive('system')->andReturn($host);
        $dind->shouldReceive('shell')->andReturn(new ShellOperations($dind));
        $dind->shouldReceive('accountDaemon')->andReturn(new AccountDaemon($dind));

        return $dind;
    }
}
