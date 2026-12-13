<?php

namespace Tests\Integration\Workload;

use App\Lib\Deploy\Workload\Workload;
use App\System\Project\Dind\WorkerHealth;
use App\System\Project\Dind\WorkerProcesses;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A running process is not a healthy worker while a domain still sends visitors to it, where they get a 502. */
class WorkerDomainHealthTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_running_worker_that_still_has_its_domain_is_not_healthy(): void
    {
        $user = $this->makeUser('wrkdomain', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']]);
        $this->makeMainDomain($user, 'wrkdomain.example.test');

        $report = $this->health()->report($user);

        $this->assertFalse($report['healthy']);
        $this->assertNotSame('ok', $report['serving']);
        $this->assertSame('worker-has-domain', $report['checks'][0]['id'] ?? null);
        $this->assertStringContainsString('wrkdomain.example.test', (string) $report['checks'][0]['detail']);
    }

    private function health(): WorkerHealth
    {
        $processes = $this->createStub(WorkerProcesses::class);
        $processes->method('rows')->willReturn([[
            'service' => 'app',
            'container' => 'project-app-1',
            'state' => 'running',
            'exit_code' => 0,
            'restarts' => 0,
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
        ]]);
        $processes->method('lastLines')->willReturn([]);

        return new WorkerHealth($processes);
    }
}
