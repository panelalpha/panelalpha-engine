<?php

namespace Tests\Integration\Workload;

use App\Lib\Deploy\Workload\WorkerState;
use App\Lib\Deploy\Workload\Workload;
use App\Models\User;
use App\System\Project\Dind\WorkerHealth;
use App\System\Project\Dind\WorkerProcesses;
use Tests\TestCase;

/**
 * A worker's health is its process, not an HTTP answer: what the sweep and the project info read of it.
 *
 * @psalm-import-type WorkerRow from WorkerState
 */
class WorkerHealthTest extends TestCase
{
    /** @var ?list<WorkerRow> */
    private ?array $rows = [];

    public function test_a_running_worker_is_healthy_with_its_uptime_and_last_lines(): void
    {
        $this->rows = [self::row('running', 0, gmdate('Y-m-d\TH:i:s\Z', time() - 120))];

        $report = $this->health()->report(self::worker());

        $this->assertTrue($report['healthy']);
        $this->assertSame('ok', $report['serving']);
        $this->assertSame([], $report['ports']);
        $this->assertSame([], $report['checks']);
        $this->assertSame('running', $report['workers'][0]['state']);
        $this->assertNull($report['workers'][0]['exit_code']);
        $this->assertEqualsWithDelta(120, $report['workers'][0]['uptime_seconds'], 5);
        $this->assertSame(['tick 41', 'tick 42'], $report['workers'][0]['log_tail']);
    }

    public function test_a_crash_loop_gets_the_worker_restarting_signal(): void
    {
        $this->rows = [self::row('restarting', 7)];

        $report = $this->health()->report(self::worker());

        $this->assertFalse($report['healthy']);
        $this->assertSame(WorkerState::SERVING_RESTARTING, $report['serving']);
        $this->assertSame(WorkerState::CHECK_RESTARTING, $report['checks'][0]['id']);
    }

    public function test_a_worker_that_restarted_since_the_last_look_is_restarting_even_when_running_again(): void
    {
        $this->rows = [self::row('running', 3)];
        $user = self::worker([WorkerHealth::DETAIL => [['service' => 'app', 'container' => 'acme-app-1', 'state' => 'running', 'exit_code' => null, 'restarts' => 2, 'started_at' => null]]]);

        $this->assertSame(WorkerState::SERVING_RESTARTING, $this->health()->report($user)['serving']);
    }

    public function test_a_stopped_worker_gets_the_worker_exited_signal(): void
    {
        $this->rows = [self::row('exited', 0)];

        $report = $this->health()->report(self::worker());

        $this->assertSame(WorkerState::SERVING_EXITED, $report['serving']);
        $this->assertSame(0, $report['workers'][0]['exit_code']);
        $this->assertNull($report['workers'][0]['uptime_seconds']);
    }

    public function test_an_unreachable_daemon_is_unhealthy_with_no_verdict_invented(): void
    {
        $this->rows = null;

        $report = $this->health()->report(self::worker());

        $this->assertFalse($report['healthy']);
        $this->assertArrayNotHasKey('serving', $report);
    }

    public function test_a_web_projects_marked_worker_adds_its_failing_check_beside_the_http_ones(): void
    {
        $this->rows = [['service' => 'queue'] + self::row('exited', 0)];
        $user = new User;
        $user->setDetails([Workload::DETAIL => Workload::WEB, Workload::DETAIL_SERVICES => ['queue']]);
        $web = ['healthy' => true, 'serving' => 'ok', 'checks' => [['id' => 'http', 'status' => 'pass']]];

        $report = $this->health()->withMarkedWorkers($web, $user);

        $this->assertSame(['http', WorkerState::CHECK_EXITED], array_column($report['checks'], 'id'));
        $this->assertSame('queue', $report['workers'][0]['service']);
    }

    private function health(): WorkerHealth
    {
        $processes = $this->createStub(WorkerProcesses::class);
        $processes->method('rows')->willReturnCallback(fn (): ?array => $this->rows);
        $processes->method('lastLines')->willReturn(['acme-app-1' => ['tick 41', 'tick 42']]);

        return new WorkerHealth($processes);
    }

    /** @param  array<string, mixed>  $details */
    private static function worker(array $details = []): User
    {
        $user = new User;
        $user->setDetails([Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app'], ...$details]);

        return $user;
    }

    /** @return WorkerRow */
    private static function row(string $state, int $restarts, ?string $startedAt = '2026-11-26T09:59:50Z'): array
    {
        return [
            'service' => 'app',
            'container' => 'acme-app-1',
            'state' => $state,
            'exit_code' => 0,
            'restarts' => $restarts,
            'started_at' => $startedAt,
        ];
    }
}
