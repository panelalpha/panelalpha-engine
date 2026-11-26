<?php

namespace Tests\Unit\Deploy\Workload;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Workload\AppWorkload;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Deploy\Workload\WorkloadDecision;
use PHPUnit\Framework\TestCase;

/**
 * What a deploy runs a project as: never guessed from the files, only read from the project's setting, its app
 * config's `workload:`, or a compose file whose every long-running service the app config marks a worker.
 */
class WorkloadDecisionTest extends TestCase
{
    public function test_a_project_that_says_nothing_is_web(): void
    {
        $decision = WorkloadDecision::resolve(null, null, null);

        $this->assertSame(Workload::WEB, $decision->workload);
        $this->assertSame([], $decision->services);
        $this->assertFalse($decision->isWorker());
    }

    public function test_the_setting_makes_the_generated_app_service_the_worker(): void
    {
        $decision = WorkloadDecision::resolve(Workload::WORKER, null, null);

        $this->assertTrue($decision->isWorker());
        $this->assertSame(['app'], $decision->services);
        $this->assertSame([Workload::DETAIL => 'worker', Workload::DETAIL_SERVICES => ['app']], $decision->snapshot());
    }

    public function test_the_app_config_decides_when_the_project_has_no_setting(): void
    {
        $this->assertTrue(WorkloadDecision::resolve(null, self::declared("workload: worker\n"), null)->isWorker());
    }

    public function test_the_projects_own_setting_wins_over_the_app_config(): void
    {
        $this->assertFalse(WorkloadDecision::resolve(Workload::WEB, self::declared("workload: worker\n"), null)->isWorker());
    }

    public function test_a_compose_web_project_runs_only_the_marked_service_as_a_worker(): void
    {
        $decision = WorkloadDecision::resolve(null, self::declared("services:\n  queue:\n    workload: worker\n"), self::compose());

        $this->assertSame(Workload::WEB, $decision->workload);
        $this->assertSame(['queue'], $decision->services);
    }

    public function test_a_compose_project_whose_every_long_running_service_is_marked_is_a_worker(): void
    {
        $declared = self::declared("services:\n  web:\n    workload: worker\n  queue:\n    workload: worker\n  redis:\n    workload: worker\n");

        $decision = WorkloadDecision::resolve(null, $declared, self::compose());

        $this->assertTrue($decision->isWorker());
        $this->assertSame(['web', 'queue', 'redis'], $decision->services);
    }

    public function test_a_worker_compose_project_runs_every_long_running_service_as_a_worker(): void
    {
        $decision = WorkloadDecision::resolve(Workload::WORKER, null, self::compose());

        $this->assertSame(['web', 'queue', 'redis'], $decision->services);
    }

    public function test_a_marked_name_the_compose_file_lacks_is_reported(): void
    {
        $decision = WorkloadDecision::resolve(null, self::declared("services:\n  jobs:\n    workload: worker\n"), self::compose());

        $this->assertSame(['jobs'], $decision->unknown);
        $this->assertSame([], $decision->services);
    }

    public function test_a_compose_label_marks_a_service_a_worker_in_its_map_or_list_form(): void
    {
        $compose = self::compose();
        $compose['services']['queue']['labels'] = ['panelalpha.workload' => 'worker', 'traefik.enable' => 'false'];
        $compose['services']['redis']['labels'] = ['com.example.tier=cache', 'panelalpha.workload=worker'];

        $decision = WorkloadDecision::resolve(null, null, $compose);

        $this->assertSame(Workload::WEB, $decision->workload);
        $this->assertSame(['queue', 'redis'], $decision->services);
    }

    public function test_the_app_config_wins_over_a_label_on_the_same_service(): void
    {
        $compose = self::compose();
        $compose['services']['queue']['labels'] = ['panelalpha.workload' => 'worker'];
        $compose['services']['redis']['labels'] = ['panelalpha.workload' => 'worker'];

        $decision = WorkloadDecision::resolve(null, self::declared("services:\n  queue:\n    workload: web\n"), $compose);

        $this->assertSame(['redis'], $decision->services);
    }

    public function test_a_compose_project_whose_every_long_running_service_is_labelled_is_a_worker(): void
    {
        $compose = self::compose();
        foreach (['web', 'queue', 'redis'] as $name) {
            $compose['services'][$name]['labels'] = ['panelalpha.workload=worker'];
        }

        $this->assertTrue(WorkloadDecision::resolve(null, null, $compose)->isWorker());
    }

    private static function declared(string $yaml): ?AppWorkload
    {
        return AppConfig::fromYaml($yaml)?->workload();
    }

    /** @return array<string, mixed> */
    private static function compose(): array
    {
        return ['services' => [
            'web' => ['image' => 'web', 'ports' => ['8080:8080']],
            'queue' => ['image' => 'web', 'command' => 'node worker.js'],
            'redis' => ['image' => 'redis:7'],
            'migrate' => ['image' => 'web', 'restart' => 'no', 'command' => 'node migrate.js'],
            'tools' => ['image' => 'web', 'profiles' => ['tools']],
        ]];
    }
}
