<?php

namespace Tests\Unit\Deploy\Workload;

use App\Lib\Deploy\Workload\WorkerState;
use PHPUnit\Framework\TestCase;

/**
 * A worker judged by its process, from `docker inspect`: running and not restarting is healthy; a process that
 * exited, even with code 0, restarts, or has no container is not.
 */
class WorkerStateTest extends TestCase
{
    public function test_a_running_worker_is_healthy(): void
    {
        $rows = WorkerState::rows([self::inspected('running', 0, 0)], ['app']);

        $this->assertNull(WorkerState::check(['app'], $rows, $rows));
        $this->assertSame('ok', WorkerState::serving(null));
        $this->assertSame([[
            'service' => 'app',
            'container' => 'project-app-1',
            'state' => 'running',
            'exit_code' => null,
            'restarts' => 0,
            'started_at' => '2026-11-26T10:00:00Z',
            'uptime_seconds' => 90,
        ]], WorkerState::view($rows, (int) strtotime('2026-11-26T10:01:30Z')));
    }

    public function test_an_exit_with_code_zero_is_a_failure_too(): void
    {
        $check = WorkerState::check(['app'], null, WorkerState::rows([self::inspected('exited', 0, 0)], ['app']));

        $this->assertNotNull($check);
        $this->assertSame(WorkerState::CHECK_EXITED, $check['id']);
        $this->assertSame('Docker reports app (exited with code 0, restarted 0 times).', $check['detail']);
        $this->assertSame(WorkerState::SERVING_EXITED, WorkerState::serving($check));
    }

    public function test_a_crash_loop_is_restarting_with_its_exit_code(): void
    {
        $check = WorkerState::check(['app'], null, WorkerState::rows([self::inspected('restarting', 1, 4)], ['app']));

        $this->assertNotNull($check);
        $this->assertSame(WorkerState::CHECK_RESTARTING, $check['id']);
        $this->assertStringContainsString('app (restarting, last exit code 1, restarted 4 times)', (string) $check['detail']);
        $this->assertSame(WorkerState::SERVING_RESTARTING, WorkerState::serving($check));
    }

    public function test_a_restart_since_the_last_look_counts_while_it_runs_again(): void
    {
        $before = WorkerState::rows([self::inspected('running', 0, 2)], ['app']);
        $after = WorkerState::rows([self::inspected('running', 0, 3)], ['app']);

        $this->assertSame(WorkerState::CHECK_RESTARTING, WorkerState::check(['app'], $before, $after)['id'] ?? null);
        $this->assertNull(WorkerState::check(['app'], $after, $after));
    }

    public function test_a_worker_with_no_container_is_named(): void
    {
        $check = WorkerState::check(['app', 'queue'], null, WorkerState::rows([self::inspected('running', 0, 0)], ['app', 'queue']));

        $this->assertSame(WorkerState::CHECK_NO_CONTAINER, $check['id'] ?? null);
        $this->assertStringContainsString('queue has no container', (string) $check['detail']);
    }

    public function test_containers_of_other_services_are_not_workers(): void
    {
        $this->assertSame([], WorkerState::rows([self::inspected('exited', 1, 0, 'web')], ['app']));
    }

    public function test_failure_says_what_docker_reports(): void
    {
        $this->assertSame(
            'Docker reports app (exited with code 3, restarted 0 times).',
            WorkerState::failure(['app'], null, WorkerState::rows([self::inspected('exited', 3, 0)], ['app']))
        );
    }

    /** @return array<string, mixed> */
    private static function inspected(string $status, int $exit, int $restarts, string $service = 'app'): array
    {
        return [
            'Name' => "/project-{$service}-1",
            'RestartCount' => $restarts,
            'State' => ['Status' => $status, 'ExitCode' => $exit, 'StartedAt' => '2026-11-26T10:00:00.123456789Z'],
            'Config' => ['Labels' => ['com.docker.compose.service' => $service]],
        ];
    }
}
