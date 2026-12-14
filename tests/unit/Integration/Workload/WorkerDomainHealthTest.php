<?php

namespace Tests\Integration\Workload;

use App\Lib\Deploy\Workload\Workload;
use App\Models\Domain;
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

    /** The domain record went with the switch, but the webserver still routed the name to the project: 502. */
    public function test_a_worker_whose_given_up_name_still_answers_is_not_healthy(): void
    {
        $user = $this->makeUser('wrkroute', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']], 'wrkroute.example.test');
        $asked = [];

        $report = $this->health(function (string $name) use (&$asked): array {
            $asked[] = $name;

            return ['code' => 502, 'default404' => false];
        })->report($user);

        $this->assertFalse($report['healthy']);
        $this->assertNotSame('ok', $report['serving']);
        $this->assertSame('worker-has-domain', $report['checks'][0]['id'] ?? null);
        $this->assertStringContainsString('wrkroute.example.test still answers HTTP 502', (string) $report['checks'][0]['detail']);
        $this->assertSame(['domain' => 'wrkroute.example.test', 'http_code' => 502], $report['checks'][0]['evidence']);
        $this->assertSame('wrkroute.example.test', $asked[0] ?? null);
    }

    public function test_a_worker_whose_name_the_webserver_does_not_route_is_healthy(): void
    {
        $user = $this->makeUser('wrkgone', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']], 'wrkgone.example.test');

        $report = $this->health(fn (): array => ['code' => 404, 'default404' => true])->report($user);

        $this->assertTrue($report['healthy']);
        $this->assertSame([], $report['checks']);
    }

    /** The withdraw reloads the webserver; an answer from before the reload took effect is no route. */
    public function test_a_name_that_answers_only_until_the_reload_took_effect_is_not_reported(): void
    {
        $user = $this->makeUser('wrkreload', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']], 'wrkreload.example.test');
        $answers = [['code' => 502, 'default404' => false], ['code' => 404, 'default404' => true]];

        $report = $this->health(function () use (&$answers): array {
            return array_shift($answers) ?? ['code' => 404, 'default404' => true];
        })->report($user);

        $this->assertTrue($report['healthy']);
    }

    public function test_a_name_another_project_has_taken_is_not_asked(): void
    {
        $user = $this->makeUser('wrkold', [Workload::DETAIL => Workload::WORKER, Workload::DETAIL_SERVICES => ['app']], 'shared.example.test');
        $web = $this->makeUser('webnew');
        $this->makeMainDomain($web, 'webnew.example.test');
        Domain::create(['user_id' => $web->id, 'domain' => 'shared.example.test', 'type' => 'addon', 'details' => ['document_root' => '/shared.example.test/public_html']]);

        $report = $this->health(function (): array {
            $this->fail('the name is another project\'s');
        })->report($user);

        $this->assertTrue($report['healthy']);
    }

    /** @param  (\Closure(string): array{code: int, default404: bool})|null  $edge */
    private function health(?\Closure $edge = null): WorkerHealth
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

        return new WorkerHealth($processes, $edge, static function (): void {});
    }
}
