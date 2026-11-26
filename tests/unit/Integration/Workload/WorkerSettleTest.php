<?php

namespace Tests\Integration\Workload;

use App\Lib\Deploy\Workload\WorkerState;
use App\System\Project\Dind\WorkerProcesses;
use App\System\Project\Dind\WorkerSettle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * The settle window a worker's deploy is judged by: it passes only when the process runs, unrestarted, for the whole
 * window, and a failure names what Docker reports and what the process printed.
 *
 * @psalm-import-type WorkerRow from WorkerState
 */
class WorkerSettleTest extends TestCase
{
    /** @var list<?list<WorkerRow>> */
    private array $looks = [];

    private int $looked = 0;

    /** @var array<string, list<string>> */
    private array $printed = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 10:00:00');
        Sleep::fake(syncWithCarbon: true);
        config(['deploy.worker_settle_seconds' => 30]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Sleep::fake(false);
        parent::tearDown();
    }

    public function test_a_worker_that_keeps_running_through_the_window_settles(): void
    {
        $this->looks = [[self::row('running', 0)]];

        $this->assertNull($this->settle()->failure(['app'], null));
        $this->assertGreaterThanOrEqual(16, $this->looked, 'it is looked at every 2 s through 30 s');
        Sleep::assertSleptTimes(15);
    }

    public function test_a_worker_that_exits_fails_with_its_exit_code_and_last_lines(): void
    {
        $this->looks = [[self::row('running', 0)], [self::row('running', 0)], [self::row('exited', 0, 3)]];
        $this->printed = ['acme-app-1' => ['connecting to the queue', 'Error: QUEUE_URL is not set']];

        $failure = (string) $this->settle()->failure(['app'], null);

        $this->assertStringStartsWith('The worker did not stay running: Docker reports app (exited with code 3, restarted 0 times).', $failure);
        $this->assertStringContainsString("What it printed last:\nconnecting to the queue\nError: QUEUE_URL is not set", $failure);
    }

    public function test_an_exit_with_code_zero_is_a_failure_too(): void
    {
        $this->looks = [[self::row('exited', 0, 0)]];

        $this->assertStringContainsString('exited with code 0', (string) $this->settle()->failure(['app'], null));
    }

    public function test_a_restart_inside_the_window_fails_even_when_docker_shows_it_running_again(): void
    {
        $this->looks = [[self::row('running', 0)], [self::row('running', 1)]];

        $failure = (string) $this->settle()->failure(['app'], null);

        $this->assertStringContainsString('app (running again, restarted 1 time)', $failure);
    }

    public function test_a_crash_loop_is_reported_as_restarting(): void
    {
        $this->looks = [[self::row('restarting', 4, 1)]];

        $this->assertStringContainsString('app (restarting, last exit code 1, restarted 4 times)', (string) $this->settle()->failure(['app'], null));
    }

    public function test_a_worker_service_with_no_container_fails(): void
    {
        $this->looks = [[]];

        $this->assertStringContainsString('app has no container', (string) $this->settle()->failure(['app'], null));
    }

    public function test_the_window_is_the_configured_one(): void
    {
        config(['deploy.worker_settle_seconds' => 4]);
        $this->looks = [[self::row('running', 0)]];

        $this->assertNull($this->settle()->failure(['app'], null));
        Sleep::assertSleptTimes(2);
    }

    private function settle(): WorkerSettle
    {
        $processes = $this->createStub(WorkerProcesses::class);
        $processes->method('rows')->willReturnCallback(function (): ?array {
            return $this->looks[min($this->looked++, count($this->looks) - 1)];
        });
        $processes->method('lastLines')->willReturnCallback(fn (): array => $this->printed);

        return new WorkerSettle($processes);
    }

    /** @return WorkerRow */
    private static function row(string $state, int $restarts, int $exitCode = 0): array
    {
        return [
            'service' => 'app',
            'container' => 'acme-app-1',
            'state' => $state,
            'exit_code' => $exitCode,
            'restarts' => $restarts,
            'started_at' => '2026-11-26T09:59:50Z',
        ];
    }
}
