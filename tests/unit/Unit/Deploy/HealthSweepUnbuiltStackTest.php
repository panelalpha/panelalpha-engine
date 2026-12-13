<?php

namespace Tests\Unit\Deploy;

use App\Console\Commands\Deploy\HealthReportCommand;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\System\Project\Dind\AppHealth;
use PHPUnit\Framework\TestCase;

/**
 * The periodic sweep reports "no application container" only for a stack that was built and has lost its container,
 * not for an account whose deploy never built one (an archive refused before unpacking, a missing branch), which the
 * deploy already reported with its cause.
 */
class HealthSweepUnbuiltStackTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function noContainer(): array
    {
        return [
            AppHealth::DETAIL_CHECKED => true,
            AppHealth::DETAIL_HEALTHY => false,
            AppHealth::DETAIL_SERVING => 'stopped',
            AppHealth::DETAIL_PORTS => [['port' => 8080, 'status' => AppHealth::STATUS_FAIL, 'http_code' => null]],
            AppHealth::DETAIL_CHECKS => [['id' => AppHealth::CHECK_APP_NO_CONTAINER, 'severity' => 'error', 'message' => 'The project has no application container.']],
        ];
    }

    public function test_no_container_behind_a_deploy_that_never_built_one_is_not_sent(): void
    {
        foreach ([DeployLogger::STATUS_FAILED, DeployLogger::STATUS_CANCELLED, DeployLogger::STATUS_RUNNING, DeployLogger::STATUS_WAITING] as $status) {
            $this->assertFalse(
                HealthReportCommand::worthReporting(self::noContainer(), ['id' => '20261209-234102-5547d5', 'status' => $status]),
                "last deploy {$status}",
            );
        }
        $this->assertFalse(HealthReportCommand::worthReporting(self::noContainer(), null), 'no deploy on record');
        $this->assertFalse(HealthReportCommand::worthReporting(self::noContainer(), []), 'a latest.json with no status');
    }

    public function test_no_container_after_a_deploy_that_built_the_stack_is_sent(): void
    {
        foreach ([DeployLogger::STATUS_SUCCESS, DeployLogger::STATUS_PARTIAL] as $status) {
            $this->assertTrue(
                HealthReportCommand::worthReporting(self::noContainer(), ['id' => '20261124-145805-c0a008', 'status' => $status]),
                "last deploy {$status}",
            );
        }
    }

    /** Every other finding is sent as before, whatever the last deploy did. */
    public function test_other_findings_are_sent_whatever_the_last_deploy_did(): void
    {
        $stopped = [AppHealth::DETAIL_CHECKS => [['id' => 'app-stopped', 'severity' => 'error']]];
        $silent = [
            AppHealth::DETAIL_CHECKED => true,
            AppHealth::DETAIL_HEALTHY => false,
            AppHealth::DETAIL_PORTS => [['port' => 3000, 'status' => AppHealth::STATUS_FAIL, 'http_code' => null]],
            AppHealth::DETAIL_CHECKS => [],
        ];

        foreach ([$stopped, $silent] as $details) {
            $this->assertTrue(HealthReportCommand::worthReporting($details, ['status' => DeployLogger::STATUS_FAILED]));
            $this->assertTrue(HealthReportCommand::worthReporting($details, null));
        }
    }
}
