<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Filesystem;
use App\System\PanelEditionSwitch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;

/**
 * The panel edition switch's run record read back from the host, and the job it hands to the root broker.
 */
class PanelEditionSwitchTest extends TestCase
{
    private const DIR = PanelEditionSwitch::LOGS_DIR . '/latest';

    private string $engineDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->engineDir = sys_get_temp_dir() . '/pa-panel-edition-' . bin2hex(random_bytes(6));
        mkdir($this->engineDir . '/scripts', 0755, true);
        touch($this->engineDir . '/scripts/panel-edition-switch.sh');
        touch($this->engineDir . '/scripts/installer.sh');
        putenv('PA_ROOT_LOCAL_ROOTS=' . json_encode(['engine' => $this->engineDir]));
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        unlink($this->engineDir . '/scripts/panel-edition-switch.sh');
        unlink($this->engineDir . '/scripts/installer.sh');
        rmdir($this->engineDir . '/scripts');
        rmdir($this->engineDir);
        parent::tearDown();
    }

    /** @param array<string, string> $files */
    private function switch(array $files, int $exitCode = 0, bool $exists = true): array
    {
        $fs = new FakeEditionFilesystem();
        $fs->directories = $exists ? [self::DIR] : [];
        foreach ($files as $name => $value) {
            $fs->files[self::DIR . '/' . $name] = $value;
        }
        $system = new FakeEditionSystem($fs, $this->engineDir, $exitCode);

        return [new PanelEditionSwitch($system), $system];
    }

    public function test_no_record_is_idle(): void
    {
        [$switch] = $this->switch([], exists: false);

        $this->assertSame([
            'status' => 'idle', 'edition' => null, 'image' => null, 'previous_image' => null, 'run_id' => null,
            'started_at' => null, 'finished_at' => null, 'reason' => null,
        ], $switch->status());
        $this->assertFalse($switch->isRunning());
    }

    public function test_a_finished_run_is_reported_in_full(): void
    {
        [$switch] = $this->switch([
            'status' => "rolled_back\n",
            'edition' => "single-server-pro\n",
            'image' => "ghcr.io/panelalpha/single-server-pro:v2.1.0\n",
            'previous_image' => "ghcr.io/panelalpha/single-server-community:v2.1.0\n",
            'run_id' => "20261214-153012-a1b2c3\n",
            'started_at' => "1797262212\n",
            'finished_at' => "1797262390\n",
            'reason' => "the panel at https://panel.test answers HTTP 500, not 200\n",
        ]);

        $this->assertSame([
            'status' => 'rolled_back',
            'edition' => 'single-server-pro',
            'image' => 'ghcr.io/panelalpha/single-server-pro:v2.1.0',
            'previous_image' => 'ghcr.io/panelalpha/single-server-community:v2.1.0',
            'run_id' => '20261214-153012-a1b2c3',
            'started_at' => 1797262212,
            'finished_at' => 1797262390,
            'reason' => 'the panel at https://panel.test answers HTTP 500, not 200',
        ], $switch->status());
        $this->assertFalse($switch->isRunning());
    }

    public function test_a_queued_run_is_running_until_its_grace_ends(): void
    {
        [$switch] = $this->switch(['status' => 'queued', 'queued_at' => (string) (time() - 10)]);
        $this->assertSame('queued', $switch->status()['status']);
        $this->assertTrue($switch->isRunning());

        [$switch] = $this->switch(['status' => 'queued', 'queued_at' => (string) (time() - PanelEditionSwitch::QUEUED_GRACE_SECONDS - 1)]);
        $this->assertSame('failed', $switch->status()['status']);
        $this->assertSame('the switch never started', $switch->status()['reason']);
        $this->assertFalse($switch->isRunning());
    }

    public function test_a_running_run_is_running_while_its_process_lives(): void
    {
        [$switch, $system] = $this->switch(['status' => 'running', 'pid' => '4321']);

        $this->assertTrue($switch->isRunning());
        $this->assertSame('host.processExists', LocalRoot::action($system->commands[0]));
        $this->assertSame(['4321'], LocalRoot::values($system->commands[0]));
    }

    public function test_a_rollback_in_progress_is_reported_as_running(): void
    {
        [$switch] = $this->switch(['status' => 'rolling_back', 'pid' => '4321']);

        $this->assertSame('running', $switch->status()['status']);
        $this->assertTrue($switch->isRunning());
    }

    public function test_a_run_whose_process_is_gone_failed(): void
    {
        [$switch] = $this->switch(['status' => 'running', 'pid' => '4321'], exitCode: 1);

        $status = $switch->status();
        $this->assertSame('failed', $status['status']);
        $this->assertStringStartsWith('the switch stopped without finishing', (string) $status['reason']);
        $this->assertFalse($switch->isRunning());
    }

    public function test_start_hands_the_switch_to_the_broker_and_answers_queued(): void
    {
        [$switch, $system] = $this->switch([], exists: false);

        $answer = $switch->start('panel', 'single-server-pro', 'v2.1.0', 'ghcr.io/panelalpha/panel:v2.1.0');

        $this->assertSame('queued', $answer['status']);
        $this->assertSame('single-server-pro', $answer['edition']);
        $this->assertSame('ghcr.io/panelalpha/single-server-pro:v2.1.0', $answer['image']);
        $this->assertSame('ghcr.io/panelalpha/panel:v2.1.0', $answer['previous_image']);
        $this->assertMatchesRegularExpression('/\A\d{8}-\d{6}-[0-9a-f]{6}\z/', $answer['run_id']);
        $this->assertSame('host.enqueuePanelEditionSwitch', LocalRoot::action($system->commands[0]));
        $this->assertSame(
            [$this->engineDir, $answer['run_id'], 'panel', 'single-server-pro', 'v2.1.0', 'ghcr.io/panelalpha/panel:v2.1.0'],
            LocalRoot::values($system->commands[0])
        );
    }

    public function test_a_job_the_host_would_not_queue_is_an_error(): void
    {
        [$switch] = $this->switch([], exitCode: 1, exists: false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not be queued on the host: boom');
        $switch->start('panel', 'single-server-pro', 'v2.1.0', 'ghcr.io/panelalpha/panel:v2.1.0');
    }
}

/** @internal */
final class FakeEditionFilesystem extends Filesystem
{
    /** @var list<string> */
    public array $directories = [];

    /** @var array<string, ?string> */
    public array $files = [];

    public function __construct()
    {
    }

    public function directoryExists(string $path): bool
    {
        return in_array($path, $this->directories, true);
    }

    public function cat(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    public function mtime(string $path): ?int
    {
        return null;
    }
}

/** @internal */
final class FakeEditionSystem extends System
{
    /** @var list<list<string>> */
    public array $commands = [];

    public function __construct(
        private FakeEditionFilesystem $fs,
        private string $engineDir,
        private int $exitCode = 0,
    ) {
    }

    public function engineDirPath(): string
    {
        return $this->engineDir;
    }

    public function filesystem(): Filesystem
    {
        return $this->fs;
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $this->commands[] = is_array($cmd) ? array_values($cmd) : [$cmd];

        return $this->exitCode === 0 ? FakeProcess::ok() : FakeProcess::failed('boom', $this->exitCode);
    }
}
