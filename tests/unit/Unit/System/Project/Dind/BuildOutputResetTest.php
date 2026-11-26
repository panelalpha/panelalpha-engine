<?php

namespace Tests\Unit\System\Project\Dind;

use App\System;
use App\System\Project\Dind\BuildOutputReset;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A rebuild in place of a Next.js app failed `next build` on route-cache files `next start` had written as root; the
 * checkout goes back to the account and the last build's output goes, its cache kept, before the build runs.
 */
class BuildOutputResetTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-reset-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_the_checkout_is_handed_back_to_the_account(): void
    {
        $system = $this->system();

        (new BuildOutputReset($system, null))->handBack('/home/acme/project', 1001, 1002);

        $this->assertSame([['files', 'handTreeToAccount', '/home/acme/project', '1001', '1002', '0']], $system->requests);
    }

    public function test_a_folder_goes_but_the_build_cache_it_keeps(): void
    {
        $this->make('.next/cache/webpack/x', '.next/server/route-cache/r1.html', '.next/BUILD_ID', 'out/index.html', 'src/page.js');
        $system = $this->system();

        (new BuildOutputReset($system, null))->removeOutput($this->dir, ['.next' => ['cache'], 'out' => []]);

        $this->assertCount(1, $system->requests);
        $this->assertSame(['files', 'removeTree'], array_slice($system->requests[0], 0, 2));
        $this->assertEqualsCanonicalizing(
            [$this->dir.'/.next/BUILD_ID', $this->dir.'/.next/server', $this->dir.'/out'],
            array_slice($system->requests[0], 2)
        );
    }

    public function test_a_missing_folder_or_one_reached_through_a_link_is_left_alone(): void
    {
        mkdir($this->dir.'/elsewhere');
        symlink($this->dir.'/elsewhere', $this->dir.'/dist');
        mkdir($this->dir.'/real');
        symlink($this->dir.'/real', $this->dir.'/linked');
        $system = $this->system();

        (new BuildOutputReset($system, null))->removeOutput($this->dir, ['dist' => [], 'build' => [], 'linked/out' => [], '../up' => [], '.' => []]);

        $this->assertSame([], $system->requests);
    }

    private function make(string ...$files): void
    {
        foreach ($files as $file) {
            $path = $this->dir.'/'.$file;
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'x');
        }
    }

    private function system(): System
    {
        return new class extends System
        {
            /** @var list<list<string>> area, action and arguments of each root request */
            public array $requests = [];

            public function __construct() {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->record($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->record($cmd);
                $process = new Process(['true']);
                $process->run();

                return $process;
            }

            /** @param  string|list<string>  $cmd */
            private function record(string|array $cmd): void
            {
                $argv = (array) $cmd;
                $at = (int) array_search('--', $argv, true);
                $this->requests[] = [...explode('.', (string) $argv[$at - 1], 2), ...array_slice($argv, $at + 1)];
            }
        };
    }
}
