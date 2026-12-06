<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Filesystem;
use App\System\Services\Webserver;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class ChangeWebserverWebserverTest extends TestCase
{
    private string $logRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logRoot = sys_get_temp_dir() . '/pa-change-ws-' . bin2hex(random_bytes(4));
        mkdir($this->logRoot, 0777, true);
        mkdir($this->engineDir(), 0755);
        chmod($this->engineDir(), 0755);
        putenv('PA_ROOT_LOCAL_ROOTS=' . json_encode(['engine' => $this->engineDir()]));
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        $this->removeTree($this->logRoot);
        parent::tearDown();
    }

    public function test_get_latest_change_webserver_info_returns_null_when_log_dir_missing(): void
    {
        $system = $this->systemWithLogRoot($this->logRoot . '/missing');

        $this->assertNull($system->webserver()->getLatestChangeWebserverInfo());
    }

    public function test_get_latest_change_webserver_info_reads_log_artifacts(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "4242\n");
        file_put_contents("{$latest}/exit_code", "0\n");
        file_put_contents("{$latest}/stdout", "line1\n\x1B[31mcolored\x1B[0m\n");
        file_put_contents("{$latest}/stderr", "warn\n");
        file_put_contents("{$latest}/from_version", 'nginx');
        file_put_contents("{$latest}/to_version", 'litespeed');
        touch($latest, 1_800_000_000);
        touch("{$latest}/pid", 1_700_000_000);
        touch("{$latest}/exit_code", 1_700_000_100);

        $info = $this->systemWithLogRoot($this->logRoot)->webserver()->getLatestChangeWebserverInfo();

        $this->assertNotNull($info);
        $this->assertSame(1_700_000_000, $info['started_at']);
        $this->assertSame(1_700_000_100, $info['finished_at']);
        $this->assertSame(4242, $info['pid']);
        $this->assertSame(0, $info['exit_code']);
        $this->assertStringContainsString('colored', (string) $info['tail_stdout']);
        $this->assertStringNotContainsString("\x1B[", (string) $info['tail_stdout']);
        $this->assertSame('warn', trim((string) $info['tail_stderr']));
        $this->assertSame('nginx', $info['from_version']);
        $this->assertSame('litespeed', $info['to_version']);
        // The fixture is read through a mapped filesystem; the path reported is the host's.
        $this->assertSame('/opt/panelalpha/log/change-webserver/latest', $info['logs_path']);
    }

    /**
     * retest 6 on .118: /system/info spent half a second on this, a root broker call per file. A finished run is read
     * once; afterwards only its pid file's time is, until a new run writes a new one.
     */
    public function test_a_finished_run_is_read_once_and_a_new_run_read_afresh(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "4242\n");
        file_put_contents("{$latest}/exit_code", "0\n");
        file_put_contents("{$latest}/stdout", "done\n");
        touch("{$latest}/pid", time() - 120);
        touch("{$latest}/exit_code", time() - 60);
        $system = $this->systemWithLogRoot($this->logRoot);

        $first = $system->webserver()->getLatestChangeWebserverInfo();
        $reads = count($system->fsCalls);
        $second = $system->webserver()->getLatestChangeWebserverInfo();

        $this->assertSame($first, $second);
        $this->assertSame(['mtime /opt/panelalpha/log/change-webserver/latest/pid'], array_slice($system->fsCalls, $reads));

        file_put_contents("{$latest}/pid", "5151\n");
        touch("{$latest}/pid", time() - 30);
        unlink("{$latest}/exit_code");
        $running = $system->webserver()->getLatestChangeWebserverInfo();

        $this->assertSame(5151, $running['pid']);
        $this->assertNull($running['exit_code']);
        $reads = count($system->fsCalls);
        $system->webserver()->getLatestChangeWebserverInfo();
        $this->assertGreaterThan(1, count($system->fsCalls) - $reads, 'a run still going is read every time');
    }

    /** The run directory's own time moves as files are written into it; the pid file's does not. */
    public function test_started_at_is_null_when_the_run_left_no_pid(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/exit_code", "0\n");
        touch($latest, 1_800_000_000);

        $info = $this->systemWithLogRoot($this->logRoot)->webserver()->getLatestChangeWebserverInfo();

        $this->assertNotNull($info);
        $this->assertNull($info['started_at']);
    }

    public function test_run_change_webserver_script_without_serial(): void
    {
        $system = new class ($this->engineDir()) extends System {
            public ?array $lastCommand = null;

            public function __construct(private string $engineDir)
            {
            }

            public function engineDirPath(): string
            {
                return $this->engineDir;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->lastCommand = LocalRoot::plain(is_array($cmd) ? $cmd : [$cmd]);
                $process = Process::fromShellCommandline('true');
                $process->run();

                return $process;
            }
        };

        $system->webserver()->runChangeWebserverScript('litespeed');

        $this->assertNotNull($system->lastCommand);
        $this->assertContains('--php-webserver', $system->lastCommand);
        $this->assertContains('litespeed', $system->lastCommand);
        $this->assertContains('--background', $system->lastCommand);
        $this->assertContains(
            $system->engineDirPath() . '/webserver.sh',
            $system->lastCommand
        );
        $this->assertFalse(
            (bool) array_filter(
                $system->lastCommand,
                fn ($arg) => str_starts_with((string) $arg, '--serial-no=')
            )
        );
    }

    public function test_run_change_webserver_script_with_serial(): void
    {
        $system = new class ($this->engineDir()) extends System {
            public ?array $lastCommand = null;

            public function __construct(private string $engineDir)
            {
            }

            public function engineDirPath(): string
            {
                return $this->engineDir;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->lastCommand = LocalRoot::plain(is_array($cmd) ? $cmd : [$cmd]);
                $process = Process::fromShellCommandline('true');
                $process->run();

                return $process;
            }
        };

        $system->webserver()->runChangeWebserverScript('litespeed', 'SERIAL123');

        $this->assertNotNull($system->lastCommand);
        $this->assertContains('--serial-no=SERIAL123', $system->lastCommand);
        $this->assertContains('--background', $system->lastCommand);
    }

    public function test_is_change_webserver_script_running_false_when_log_dir_missing(): void
    {
        $system = $this->systemWithLogRoot($this->logRoot . '/missing');

        $this->assertFalse($system->webserver()->isChangeWebserverScriptRunning());
    }

    public function test_webserver_script_parse_args_handles_php_argument_order(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('bash integration script is not run on Windows CI hosts');
        }

        $scriptPath = dirname(__DIR__, 4) . '/tests/scripts/webserver-parse-args.test.sh';
        $this->assertFileExists($scriptPath);

        $process = Process::fromShellCommandline('bash ' . escapeshellarg($scriptPath));
        $process->run();

        $this->assertTrue(
            $process->isSuccessful(),
            $process->getOutput() . $process->getErrorOutput()
        );
        $this->assertStringContainsString('PASS:', $process->getOutput());
    }

    /** tests/scripts/webserver-change-runs.test.sh: a switch keeps the newest run logs and removes the older ones. */
    public function test_webserver_script_keeps_only_the_newest_change_runs(): void
    {
        $process = Process::fromShellCommandline('bash ' . escapeshellarg(dirname(__DIR__, 4) . '/tests/scripts/webserver-change-runs.test.sh'));
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString('All passed.', $process->getOutput());
    }

    public function test_is_change_webserver_script_running_uses_kill_zero_on_pid(): void
    {
        mkdir($this->logRoot.'/latest', 0777, true);
        file_put_contents($this->logRoot.'/latest/pid', "99\n");

        $system = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 0);
        $this->assertTrue($system->webserver()->isChangeWebserverScriptRunning());

        $system = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 1);
        $this->assertFalse($system->webserver()->isChangeWebserverScriptRunning());
    }

    public function test_is_change_webserver_script_running_false_without_a_pid(): void
    {
        mkdir($this->logRoot.'/latest', 0777, true);

        $this->assertFalse($this->systemWithLogRoot($this->logRoot, killZeroExitCode: 0)->webserver()->isChangeWebserverScriptRunning());
    }

    private function systemWithLogRoot(string $logRoot, ?int $killZeroExitCode = null): System
    {
        return new class ($logRoot, $killZeroExitCode) extends System {
            /** @var list<string> */
            public array $fsCalls = [];

            public function __construct(
                private string $logRoot,
                private ?int $killZeroExitCode,
            ) {
            }

            public function webserver(): Webserver
            {
                return new Webserver($this);
            }

            public function filesystem(): Filesystem
            {
                return new class ($this, $this->logRoot) extends Filesystem {
                    public function __construct(
                        private System $owner,
                        private string $logRoot,
                    ) {
                        parent::__construct($owner);
                    }

                    public function directoryExists(string $path): bool
                    {
                        $this->owner->fsCalls[] = "directoryExists {$path}";
                        if ($path === '/opt/panelalpha/log/change-webserver/latest') {
                            return is_dir($this->logRoot . '/latest');
                        }

                        return is_dir($path);
                    }

                    public function cat(string $path): ?string
                    {
                        $this->owner->fsCalls[] = "cat {$path}";
                        $mapped = $this->mapPath($path);
                        if ($mapped === null || !is_file($mapped)) {
                            return null;
                        }

                        return file_get_contents($mapped) ?: null;
                    }

                    public function tail(string $path, int $lines): ?string
                    {
                        $this->owner->fsCalls[] = "tail {$path}";
                        $mapped = $this->mapPath($path);
                        if ($mapped === null || !is_file($mapped)) {
                            return null;
                        }
                        $content = file($mapped, FILE_IGNORE_NEW_LINES);
                        if ($content === false) {
                            return null;
                        }

                        return implode("\n", array_slice($content, -$lines));
                    }

                    public function mtime(string $path): ?int
                    {
                        $this->owner->fsCalls[] = "mtime {$path}";
                        $mapped = $this->mapPath($path);
                        if ($mapped === null || !file_exists($mapped)) {
                            return null;
                        }

                        return filemtime($mapped) ?: null;
                    }

                    private function mapPath(string $path): ?string
                    {
                        $prefix = '/opt/panelalpha/log/change-webserver/latest';
                        if (!str_starts_with($path, $prefix)) {
                            return $path;
                        }

                        return $this->logRoot . '/latest' . substr($path, strlen($prefix));
                    }
                };
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if ($this->killZeroExitCode !== null && is_array($cmd) && LocalRoot::action($cmd) === 'host.processExists') {
                    $process = Process::fromShellCommandline('exit ' . $this->killZeroExitCode);
                    $process->run();

                    return $process;
                }

                $process = Process::fromShellCommandline('true');
                $process->run();

                return $process;
            }
        };
    }

    private function engineDir(): string
    {
        return $this->logRoot . '/engine';
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
