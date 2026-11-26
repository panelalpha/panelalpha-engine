<?php

namespace Tests\Integration\Deploy\Inspect\Report;

use App\Lib\Deploy\Inspect\Report\WorkloadReport;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;

/**
 * The worker hint: suggested only when nothing names a port, a bot or queue library is there and no web framework
 * beside it, and never over what the app config declares.
 */
class WorkloadReportTest extends ReportTestCase
{
    private const NO_PORTS = ['primary' => null, 'compose' => [], 'dockerfile_expose' => null];

    public function test_a_node_bot_with_no_port_is_suggested_as_a_worker(): void
    {
        $this->write('package.json', '{"dependencies": {"telegraf": "^4.0.0", "dotenv": "^16.0.0"}}');

        $report = WorkloadReport::of($this->context(), null, self::NO_PORTS);

        $this->assertNull($report['declared']);
        $this->assertSame('worker', $report['suggested']);
        $this->assertSame(['telegraf'], $report['libraries']);
        $this->assertStringContainsString('workload: worker', (string) $report['reason']);
    }

    public function test_a_celery_project_without_a_web_framework_is_suggested(): void
    {
        $this->write('requirements.txt', "celery[redis]==5.4.0\nrequests>=2\n");

        $this->assertSame('worker', WorkloadReport::of($this->context(), null, self::NO_PORTS)['suggested']);
    }

    public function test_a_sidekiq_project_without_a_web_framework_is_suggested(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\ngem 'sidekiq'\n");

        $this->assertSame(['sidekiq'], WorkloadReport::of($this->context(), null, self::NO_PORTS)['libraries']);
    }

    public function test_a_bot_beside_a_web_framework_is_not_suggested(): void
    {
        $this->write('package.json', '{"dependencies": {"discord.js": "^14.0.0", "express": "^4.0.0"}}');

        $report = WorkloadReport::of($this->context(), null, self::NO_PORTS);

        $this->assertNull($report['suggested']);
        $this->assertSame(['discord.js'], $report['libraries']);
    }

    public function test_a_named_port_is_not_suggested(): void
    {
        $this->write('package.json', '{"dependencies": {"bullmq": "^5.0.0"}}');

        $this->assertNull(WorkloadReport::of($this->context(), null, ['dockerfile_expose' => 3000] + self::NO_PORTS)['suggested']);
        $this->assertNull(WorkloadReport::of($this->context(), null, ['compose' => [8080]] + self::NO_PORTS)['suggested']);
    }

    public function test_a_plain_web_app_is_not_suggested(): void
    {
        $this->write('package.json', '{"dependencies": {"express": "^4.0.0"}}');

        $report = WorkloadReport::of($this->context(), null, self::NO_PORTS);

        $this->assertNull($report['suggested']);
        $this->assertSame([], $report['libraries']);
    }

    public function test_what_the_app_config_declares_is_reported_and_nothing_suggested(): void
    {
        $this->write('package.json', '{"dependencies": {"telegraf": "^4.0.0"}}');
        $this->write(AppConfig::YAML_FILENAME, "workload: worker\n");

        $report = WorkloadReport::of($this->context(), AppConfig::fromYaml("workload: worker\n"), self::NO_PORTS);

        $this->assertSame('worker', $report['declared']);
        $this->assertNull($report['suggested']);
    }
}
