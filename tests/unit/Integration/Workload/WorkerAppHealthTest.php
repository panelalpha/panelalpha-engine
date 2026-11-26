<?php

namespace Tests\Integration\Workload;

use App\Console\Commands\Deploy\HealthReportCommand;
use App\Lib\Deploy\Workload\WorkerState;
use App\Lib\Deploy\Workload\Workload;
use App\Models\User;
use App\System\Project\Dind;
use App\System\Project\Dind\AppHealth;
use App\System\Project\Dind\WorkerHealth;
use App\System\Project\Dind\WorkerProcesses;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * What the health sweep records of a worker: its own serving word, so a crash loop reaches telemetry as
 * `health-worker-restarting` rather than an HTTP verdict, and each worker's state for the project info.
 */
class WorkerAppHealthTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
    }

    public function test_a_crash_looping_worker_is_recorded_as_worker_restarting_with_an_error_finding(): void
    {
        $user = $this->makeUser('fxkbot', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']]);

        $report = (new AppHealth($this->dind($user, 'restarting', 5)))->observe();

        $this->assertFalse($report['healthy']);
        $details = User::findByUsername('fxkbot')->getDetails();
        $this->assertSame(WorkerState::SERVING_RESTARTING, $details[AppHealth::DETAIL_SERVING]);
        $this->assertSame(WorkerState::CHECK_RESTARTING, $details[AppHealth::DETAIL_CHECKS][0]['id']);
        $this->assertNotSame([], AppHealth::errorCheckFindings($details));
        $this->assertSame(5, $details[WorkerHealth::DETAIL][0]['restarts']);
        $this->assertSame([], $details[AppHealth::DETAIL_PORTS]);
        $this->assertSame('worker-restarting', HealthReportCommand::row('fxkbot', $report, $details)['serving'] ?? null);
    }

    public function test_a_running_worker_is_recorded_healthy_with_no_port_probed(): void
    {
        $user = $this->makeUser('fxkbot', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']]);

        $report = (new AppHealth($this->dind($user, 'running', 0)))->observe();

        $details = User::findByUsername('fxkbot')->getDetails();
        $this->assertNull(HealthReportCommand::row('fxkbot', $report, $details), 'the sweep lists no running worker');
        $this->assertTrue($details[AppHealth::DETAIL_HEALTHY]);
        $this->assertSame('ok', $details[AppHealth::DETAIL_SERVING]);
        $this->assertSame([], $details[AppHealth::DETAIL_CHECKS]);
        $this->assertSame('running', $details[WorkerHealth::DETAIL][0]['state']);
    }

    private function dind(User $user, string $state, int $restarts): Dind
    {
        $processes = $this->createStub(WorkerProcesses::class);
        $processes->method('rows')->willReturn([[
            'service' => 'app', 'container' => 'fxkbot-app-1', 'state' => $state, 'exit_code' => 1,
            'restarts' => $restarts, 'started_at' => '2026-11-26T10:00:00Z',
        ]]);
        $processes->method('lastLines')->willReturn(['fxkbot-app-1' => ['Error: BOT_TOKEN is not set']]);
        $dind = $this->createStub(Dind::class);
        $dind->method('userModel')->willReturn($user);
        $dind->method('username')->willReturn($user->username);
        $dind->method('workerHealth')->willReturn(new WorkerHealth($processes));

        return $dind;
    }
}
