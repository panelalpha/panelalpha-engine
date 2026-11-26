<?php

namespace Tests\Unit\Deploy\Workload;

use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\ManifestException;
use PHPUnit\Framework\TestCase;

/** `workload:` and `services:` of a panelalpha.yaml: what the file can get wrong fails the deploy, naming the key. */
class AppWorkloadTest extends TestCase
{
    public function test_workload_and_marked_services_are_read(): void
    {
        $workload = AppConfig::fromYaml("workload: worker\nservices:\n  queue:\n    workload: worker\n  web:\n    workload: web\n")?->workload();

        $this->assertNotNull($workload);
        $this->assertSame('worker', $workload->workload);
        $this->assertSame(['queue'], $workload->workerServices());
    }

    public function test_a_file_without_either_key_declares_nothing(): void
    {
        $this->assertNull(AppConfig::fromYaml("description: a shop\n")?->workload());
    }

    public function test_an_unknown_workload_is_refused(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage("'workload' must be one of web, worker");

        AppConfig::fromYaml("workload: cron\n");
    }

    public function test_services_must_map_names_to_a_workload(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('services.queue must be {workload: worker|web}');

        AppConfig::fromYaml("services:\n  queue:\n    replicas: 2\n");
    }

    public function test_a_list_of_services_is_refused(): void
    {
        $this->expectException(ManifestException::class);

        AppConfig::fromYaml("services:\n  - queue\n");
    }
}
