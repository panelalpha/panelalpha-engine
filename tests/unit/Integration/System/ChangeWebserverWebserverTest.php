<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Filesystem;
use App\System\Services\Webserver;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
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
     * Each read is a root broker call per file, half a second of /system/info on a busy host. A finished run is read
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

    /**
     * Two switches at once both found none running, and the second script stopped at webserver.sh's lock
     * ("Another instance is already running.", exit 1): a 500, which the panel showed as 502 "Server Error". It is
     * the 409 a switch that finds one running gets; any other failure is still the exception with its output.
     */
    public function test_a_switch_that_finds_the_scripts_lock_held_is_a_conflict(): void
    {
        foreach (['echo "Another instance is already running."; exit 1', 'echo "Cannot open lock file" >&2; exit 1'] as $script) {
            $system = new class ($this->engineDir(), $script) extends System {
                public function __construct(private string $engineDir, private string $script) {}

                public function engineDirPath(): string
                {
                    return $this->engineDir;
                }

                public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
                {
                    $process = Process::fromShellCommandline($this->script);
                    $process->run();

                    return $process;
                }
            };

            foreach (['php webserver' => fn () => $system->webserver()->runChangeWebserverScript('litespeed'),
                'proxy server' => fn () => $system->webserver()->runChangeProxyServerScript('nginx')] as $what => $run) {
                try {
                    $run();
                    $this->fail("{$what}: no exception");
                } catch (ConflictHttpException $e) {
                    $this->assertStringContainsString('Another instance', $script, $what);
                    $this->assertSame(409, $e->getStatusCode());
                    $this->assertSame('Change webserver script is already running', $e->getMessage());
                } catch (\Exception $e) {
                    $this->assertStringContainsString('Cannot open lock file', $script, "{$what}: {$e->getMessage()}");
                    $this->assertStringContainsString('Cannot open lock file', $e->getMessage());
                }
            }
        }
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

    /**
     * The exit code is written by the run's own shell as it ends: a run killed, or stopped by a restart of the host,
     * read as in progress for good, and the Admin Area showed a switch running on an idle host.
     */
    public function test_a_run_whose_process_is_gone_without_an_exit_code_reads_as_interrupted(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "21792\n");
        file_put_contents("{$latest}/stdout", "The PHP webserver is now 'nginx', behind the nginx-proxy proxy server\n");
        $now = time();
        touch("{$latest}/pid", $now - 300);
        touch("{$latest}/stdout", $now - 200);

        $system = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 1);
        $info = $system->webserver()->getLatestChangeWebserverInfo();

        $this->assertNotNull($info);
        $this->assertTrue($info['interrupted']);
        $this->assertSame(-1, $info['exit_code']);
        $this->assertSame($now - 200, $info['finished_at'], 'it ended when it last wrote');
        $this->assertFalse($system->webserver()->isChangeWebserverScriptRunning());
    }

    /**
     * The run ends between the first read of its exit code and the check that its process is gone: it wrote its exit
     * code on the way out, and a finished switch read as interrupted to whoever asked at that moment.
     */
    public function test_a_run_that_ends_while_it_is_read_is_finished_not_interrupted(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "4242\n");
        file_put_contents("{$latest}/stdout", "Rebuilding 6 PHP hosting projects, 4 at a time...\n");
        touch("{$latest}/pid", time() - 180);

        $system = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 1, endsAtProcessCheck: "0\n");
        $info = $system->webserver()->getLatestChangeWebserverInfo();

        $this->assertNotNull($info);
        $this->assertFalse($info['interrupted']);
        $this->assertSame(0, $info['exit_code']);
        $this->assertSame(filemtime("{$latest}/exit_code"), $info['finished_at']);
    }

    /** After a restart of the host the run's pid may belong to another process: its switch read as running for good. */
    public function test_a_run_from_before_the_host_started_is_not_running_whoever_has_its_pid_now(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "53369\n");
        file_put_contents("{$latest}/stdout", "Rebuilding 3 PHP hosting projects, 3 at a time...\n");
        touch("{$latest}/pid", 1_700_000_000);
        touch("{$latest}/stdout", 1_700_000_060);

        $system = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 0);

        $this->assertFalse($system->webserver()->isChangeWebserverScriptRunning());
        $info = $system->webserver()->getLatestChangeWebserverInfo();
        $this->assertTrue($info['interrupted'] ?? null);
        $this->assertSame(1_700_000_060, $info['finished_at']);
    }

    public function test_a_finished_run_is_not_running_when_another_process_has_its_pid(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "4242\n");
        file_put_contents("{$latest}/exit_code", "0\n");

        $system = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 0);

        $this->assertFalse($system->webserver()->isChangeWebserverScriptRunning());
        $this->assertFalse($system->webserver()->getLatestChangeWebserverInfo()['interrupted'] ?? true);
    }

    public function test_a_run_still_going_is_neither_interrupted_nor_finished(): void
    {
        $latest = $this->logRoot . '/latest';
        mkdir($latest, 0777, true);
        file_put_contents("{$latest}/pid", "4242\n");
        file_put_contents("{$latest}/stdout", "Switching\n");

        $info = $this->systemWithLogRoot($this->logRoot, killZeroExitCode: 0)->webserver()->getLatestChangeWebserverInfo();

        $this->assertFalse($info['interrupted'] ?? true);
        $this->assertNull($info['exit_code']);
        $this->assertNull($info['finished_at']);
    }

    public function test_is_change_webserver_script_running_false_without_a_pid(): void
    {
        mkdir($this->logRoot.'/latest', 0777, true);

        $this->assertFalse($this->systemWithLogRoot($this->logRoot, killZeroExitCode: 0)->webserver()->isChangeWebserverScriptRunning());
    }

    /** $endsAtProcessCheck: the exit code the run writes as its process is checked, as a run that ends then does. */
    private function systemWithLogRoot(string $logRoot, ?int $killZeroExitCode = null, ?string $endsAtProcessCheck = null): System
    {
        return new class ($logRoot, $killZeroExitCode, $endsAtProcessCheck) extends System {
            /** @var list<string> */
            public array $fsCalls = [];

            public function __construct(
                private string $logRoot,
                private ?int $killZeroExitCode,
                private ?string $endsAtProcessCheck,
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
                    if ($this->endsAtProcessCheck !== null) {
                        file_put_contents($this->logRoot . '/latest/exit_code', $this->endsAtProcessCheck);
                    }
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
