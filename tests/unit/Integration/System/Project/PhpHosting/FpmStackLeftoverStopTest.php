<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\System\Project\PhpHosting\FpmStack;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The script runs here against stand-in processes titled like php-fpm masters, as `pgrep -f` sees them in the account.
 */
class FpmStackLeftoverStopTest extends TestCase
{
    /** Exits on SIGQUIT with its worker, as a php-fpm master does. */
    private const GRACEFUL = 'sleep 60 & w=$!; trap \'kill $w; exit 0\' QUIT; wait';

    /** @var list<Process> */
    private array $processes = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['pgrep', 'pkill', 'bash'] as $tool) {
            if (trim((string) shell_exec('command -v '.$tool)) === '') {
                $this->markTestSkipped("{$tool} is not available");
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0, SIGKILL);
        }
        parent::tearDown();
    }

    public function test_a_master_of_the_retired_version_is_stopped_and_another_versions_is_not(): void
    {
        $old = $this->master('8.3', self::GRACEFUL);
        $other = $this->master('8.4', self::GRACEFUL);

        $process = $this->run83();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('php-fpm8.3', $process->getOutput());
        $this->assertTrue($this->goneWithin($old, 5), 'the 8.3 master is stopped');
        $this->assertTrue($other->isRunning(), 'the 8.4 master is left alone');
    }

    public function test_a_master_that_ignores_sigquit_is_killed_with_its_workers(): void
    {
        $pidFile = (string) tempnam(sys_get_temp_dir(), 'worker');
        $master = $this->master('8.3', 'trap "" QUIT; sleep 300 & echo $! > '.escapeshellarg($pidFile).'; wait');
        $worker = $this->waitForPid($pidFile);

        $process = $this->run83();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertTrue($this->goneWithin($master, 5), 'the master is killed');
        $this->assertFalse($this->alive($worker), 'its worker is killed too');
        @unlink($pidFile);
    }

    public function test_nothing_is_done_or_said_when_no_master_runs(): void
    {
        $process = $this->run83();

        $this->assertSame(0, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
    }

    private function run83(): Process
    {
        $process = new Process(['bash', '-c', FpmStack::leftoverStopScript('8.3')], null, null, null, 30);
        $process->run();

        return $process;
    }

    private function master(string $version, string $body): Process
    {
        $title = "php-fpm: master process (/etc/php/{$version}/fpm/php-fpm.conf)";
        $process = new Process(['bash', '-c', 'exec -a '.escapeshellarg($title).' bash -c '.escapeshellarg($body)]);
        $process->start();
        $this->processes[] = $process;
        $pattern = '^php-fpm: master process \(/etc/php/'.str_replace('.', '\.', $version).'/fpm/';
        for ($i = 0; $i < 50; $i++) {
            if (trim((string) shell_exec('pgrep -f '.escapeshellarg($pattern))) !== '') {
                return $process;
            }
            usleep(100000);
        }
        $this->fail("the stand-in {$version} master did not start");
    }

    private function waitForPid(string $file): int
    {
        for ($i = 0; $i < 50; $i++) {
            $pid = (int) trim((string) @file_get_contents($file));
            if ($pid > 0) {
                return $pid;
            }
            usleep(100000);
        }
        $this->fail('the stand-in worker did not start');
    }

    /** A killed process nobody reaps stays a zombie, which signal 0 still reaches. */
    private function alive(int $pid): bool
    {
        for ($i = 0; $i < 20; $i++) {
            $stat = @file_get_contents("/proc/{$pid}/stat");
            if ($stat === false || preg_match('/\) Z /', $stat) === 1) {
                return false;
            }
            usleep(100000);
        }

        return true;
    }

    private function goneWithin(Process $process, int $seconds): bool
    {
        for ($i = 0; $i < $seconds * 10; $i++) {
            if (! $process->isRunning()) {
                return true;
            }
            usleep(100000);
        }

        return false;
    }
}
