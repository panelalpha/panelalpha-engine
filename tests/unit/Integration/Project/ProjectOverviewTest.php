<?php

namespace Tests\Integration\Project;

use App\Jobs\CopyProject;
use App\Jobs\DeleteBackup;
use App\Jobs\DeployProject;
use App\Jobs\FillFromStored;
use App\Jobs\FillProject;
use App\Jobs\PushState;
use App\Jobs\RebuildProject;
use App\Jobs\RestoreStoredInto;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\AppConfig\AppConfigLocator;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Project\ProjectDeployState;
use App\Lib\Project\ProjectOverview;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProjectOverviewTest extends TestCase
{
    private const NOW = '2026-11-24 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['deploy.recipes.store' => dirname(__DIR__, 2) . '/fixtures/recipe-store']);

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->app->forgetInstance('encrypter');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_type_is_normalized_from_the_deploy_strategy(): void
    {
        $cases = [
            'laravel' => 'laravel',
            'php' => 'php',
            'nextjs' => 'node',
            'express' => 'node',
            'django' => 'python',
            'rails' => 'ruby',
            'go' => 'go',
            'dotnet' => 'dotnet',
            'compose' => 'docker',
            'dockerfile' => 'docker',
            'static' => 'static',
            'railpack' => 'other',
            'fallback' => 'other',
        ];
        foreach ($cases as $strategy => $type) {
            $this->assertSame($type, ProjectOverview::type(['deploy_strategy' => $strategy]), $strategy);
        }

        $this->assertNull(ProjectOverview::type([]));
    }

    public function test_wordpress_is_named_whatever_strategy_deployed_it(): void
    {
        $this->assertSame('wordpress', ProjectOverview::type(['deploy_strategy' => 'compose', 'deploy_label' => 'WordPress']));
        $this->assertSame('wordpress', ProjectOverview::type(['deploy_strategy' => 'paemd'], 'https://github.com/WordPress/WordPress.git'));
    }

    public function test_status_prefers_suspended_then_failed_then_container_state(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('up-app', '-1 minute');

        $this->assertSame('suspended', $this->statusOf('down-app', 'suspended', ['deploy_strategy' => 'php']));
        $this->assertSame('none', $this->statusOf('fresh-app', 'active', []));
        $this->assertSame('failed', $this->statusOf('up-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'failed']));
        $this->assertSame('live', $this->statusOf('up-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
        $this->assertSame('down', $this->statusOf('down-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_no_recent_sample_that_saw_every_container_never_reports_down(): void
    {
        $this->sampleRun('-10 minutes', true);
        $this->sampleRun('-1 minute', false);

        $this->assertSame('live', $this->statusOf('down-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_project_seen_by_a_later_partial_sample_is_still_running(): void
    {
        $this->sampleRun('-2 minutes', true);
        $this->sampleRun('-1 minute', false);
        $this->sampled('up-app', '-1 minute');

        $this->assertSame('live', $this->statusOf('up-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_deploy_finished_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        ProjectDeployState::record('new-app', ['id' => 'd1', 'status' => 'success', 'finished_at' => Carbon::now()->subSeconds(20)->getTimestamp()]);

        $this->assertSame('live', $this->statusOf('new-app', 'active', ['deploy_strategy' => 'php']));
    }

    /** A PHP hosting deploy keeps no deploy log, so the task's completion says when it finished. */
    public function test_a_deploy_task_completed_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('php-app', '-20 seconds');

        $this->assertSame('live', $this->statusOf('php-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    /** A rebuild (and a push, restore or env change) also starts new containers the last sample has not seen. */
    public function test_a_rebuild_or_push_completed_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('rebuilt', '-20 seconds', RebuildProject::class);
        $this->deployTask('pushed', '-20 seconds', PushState::class);

        $this->assertSame('live', $this->statusOf('rebuilt', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
        $this->assertSame('live', $this->statusOf('pushed', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    /** The clone's copy task is recorded under the clone, which no sample has seen yet. */
    public function test_a_clone_completed_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('cloned', '-20 seconds', CopyProject::class);

        $this->assertSame('live', $this->statusOf('cloned', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_fill_from_another_project_completed_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('filled', '-20 seconds', FillProject::class);

        $this->assertSame('live', $this->statusOf('filled', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_fill_from_a_stored_backup_completed_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('filled-stored', '-20 seconds', FillFromStored::class);

        $this->assertSame('live', $this->statusOf('filled-stored', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_project_made_from_a_stored_backup_after_the_sample_is_not_down_yet(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('restored-stored', '-20 seconds', RestoreStoredInto::class);

        $this->assertSame('live', $this->statusOf('restored-stored', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_clone_completed_before_the_sample_that_missed_it_is_down(): void
    {
        $this->deployTask('cloned', '-3 minutes', CopyProject::class);
        $this->sampleRun('-1 minute', true);

        $this->assertSame('down', $this->statusOf('cloned', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_project_with_no_task_that_no_sample_saw_is_down(): void
    {
        $this->sampleRun('-1 minute', true);

        $this->assertSame('down', $this->statusOf('unseen', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_task_that_starts_no_containers_does_not_hide_a_down_project(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->deployTask('php-app', '-20 seconds', DeleteBackup::class);

        $this->assertSame('down', $this->statusOf('php-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_a_deploy_task_completed_before_the_sample_still_reports_down(): void
    {
        $this->deployTask('php-app', '-3 minutes');
        $this->sampleRun('-1 minute', true);

        $this->assertSame('down', $this->statusOf('php-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    public function test_the_stored_deploy_decides_building_and_failed(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('up-app', '-1 minute');
        $details = ['deploy_strategy' => 'php', 'deployment_status' => 'success'];

        ProjectDeployState::record('up-app', ['id' => 'd2', 'status' => 'running', 'finished_at' => null]);
        $this->assertSame('building', $this->statusOf('up-app', 'active', $details));

        ProjectDeployState::record('up-app', ['id' => 'd2', 'status' => 'failed', 'finished_at' => Carbon::now()->subMinutes(5)->getTimestamp()]);
        $this->assertSame('failed', $this->statusOf('up-app', 'active', $details));

        ProjectDeployState::record('up-app', ['id' => '', 'status' => 'failed']);
        $this->assertSame('live', $this->statusOf('up-app', 'active', $details), 'a pointer with no deploy has no verdict');
    }

    public function test_a_container_project_whose_app_stopped_inside_a_running_account_is_down(): void
    {
        $this->sampleRun('-3 minutes', true);
        $this->sampled('web-app', '-3 minutes');
        $this->sampledInside('web-app', '-3 minutes', 'app');
        $this->sampledInside('web-app', '-3 minutes', 'db');
        $this->sampleRun('-1 minute', true);
        $this->sampled('web-app', '-1 minute');
        $this->sampledInside('web-app', '-1 minute', 'db');
        $details = ['template' => 'dind', 'deploy_strategy' => 'node', 'deployment_status' => 'success', 'health_services' => ['app']];

        $this->assertSame('down', $this->statusOf('web-app', 'active', $details), 'the database alone does not serve the site');

        $this->sampledInside('web-app', '-1 minute', 'app');
        $this->assertSame('live', $this->statusOf('web-app', 'active', $details));
    }

    public function test_a_container_project_with_nothing_left_running_inside_is_down(): void
    {
        $this->sampleRun('-3 minutes', true);
        $this->sampled('web-app', '-3 minutes');
        $this->sampledInside('web-app', '-3 minutes', 'app');
        $this->sampleRun('-1 minute', true);
        $this->sampled('web-app', '-1 minute');

        $this->assertSame('down', $this->statusOf('web-app', 'active', ['template' => 'dind', 'deploy_strategy' => 'node', 'deployment_status' => 'success']));
    }

    /** php-fpm could not start: the account ran, every site answered 503, and the project read as live. */
    public function test_a_php_hosting_project_whose_php_fpm_the_last_rebuild_found_not_running_is_down(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('php-app', '-1 minute');
        $details = ['deploy_strategy' => 'php', 'deployment_status' => 'success'];

        $this->assertSame('down', $this->statusOf('php-app', 'active', $details + [
            'php_handler_not_running' => 'php-fpm8.4 is not running, so the sites on PHP 8.4 cannot be served.',
        ]));
        $this->assertSame('live', $this->statusOf('php-app', 'active', $details + ['php_handler_not_running' => null]));
    }

    public function test_an_app_down_inside_is_not_reported_when_the_sample_cannot_tell(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('blind-app', '-1 minute');
        $dind = ['template' => 'dind', 'deploy_strategy' => 'node', 'deployment_status' => 'success', 'health_services' => ['app']];

        $this->assertSame('live', $this->statusOf('blind-app', 'active', $dind), 'no container ever sampled inside: the host may not show them');

        $this->sampledInside('blind-app', '-1 minute', null);
        $this->assertSame('live', $this->statusOf('blind-app', 'active', $dind), 'a container the daemon did not name may be the app');

        $this->sampled('stopped-app', '-1 minute');
        $this->sampledInside('stopped-app', '-5 minutes', 'app');
        $this->assertSame('live', $this->statusOf('stopped-app', 'active', $dind + ['app_stopped_by_request' => true]), 'a stop asked for is not a fault');

        $this->sampled('php-app', '-1 minute');
        $this->assertSame('live', $this->statusOf('php-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']), 'PHP hosting runs no containers inside');
    }

    public function test_containers_sampled_only_before_the_last_deploy_say_nothing(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('redeployed', '-1 minute');
        $this->sampledInside('redeployed', '-10 minutes', 'app');
        ProjectDeployState::record('redeployed', ['id' => 'd4', 'status' => 'success', 'finished_at' => Carbon::now()->subMinutes(5)->getTimestamp()]);

        $this->assertSame('live', $this->statusOf('redeployed', 'active', ['template' => 'dind', 'deploy_strategy' => 'node']));
    }

    /** A cancel stops a first deploy before anything serves: its account container runs, with no application in it. */
    public function test_a_cancelled_first_deploy_is_not_live(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('cancelled-app', '-1 minute');
        ProjectDeployState::record('cancelled-app', ['id' => 'd5', 'status' => 'cancelled', 'finished_at' => Carbon::now()->subMinutes(5)->getTimestamp()]);

        $this->assertSame('failed', $this->statusOf('cancelled-app', 'active', ['template' => 'dind', 'deployment_status' => 'failed', 'error' => 'Deployment cancelled by user']));
        $this->assertSame('none', $this->statusOf('cancelled-app', 'active', ['template' => 'dind']), 'nothing recorded: never deployed');
    }

    /** A cancelled redeploy leaves the version that served before it. */
    public function test_a_cancelled_redeploy_keeps_the_status_of_the_app_still_serving(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('served-app', '-1 minute');
        ProjectDeployState::record('served-app', ['id' => 'd6', 'status' => 'cancelled', 'finished_at' => Carbon::now()->subMinutes(5)->getTimestamp()]);

        $this->assertSame('live', $this->statusOf('served-app', 'active', ['deploy_strategy' => 'php', 'deployment_status' => 'success']));
    }

    /** Its welcome site may be up: the project is still neither building nor deployed. */
    public function test_a_project_waiting_for_its_files_has_nothing_deployed(): void
    {
        $this->sampleRun('-1 minute', true);
        $this->sampled('empty-app', '-1 minute');
        ProjectDeployState::record('empty-app', ['id' => 'd3', 'status' => 'waiting', 'finished_at' => null]);

        $this->assertSame('none', $this->statusOf('empty-app', 'active', ['template' => 'dind']));
    }

    public function test_admin_sso_is_read_from_the_capability_list_not_from_any_mention(): void
    {
        $this->assertTrue($this->shipped('https://github.com/acme/sso-app')->supportsAdminSso());
        // Its script says in a comment why it has no users:sso.
        $this->assertFalse($this->shipped('https://github.com/acme/no-sso-app')->supportsAdminSso());
    }

    public function test_admin_sso_prefers_what_the_deploy_recorded(): void
    {
        $user = new User(['username' => 'wp']);
        $user->setDetails(['git_repo' => 'https://github.com/acme/sso-app']);
        $this->assertTrue(ProjectOverview::adminSso($user, $user->getDetails()));

        $user->setDetails(['deploy_admin_sso' => false]);
        $this->assertFalse(ProjectOverview::adminSso($user, $user->getDetails()));

        $this->assertFalse(ProjectOverview::adminSso(new User(['username' => 'bare']), []));
    }

    /**
     * @param array<string, mixed> $details
     */
    private function statusOf(string $username, string $status, array $details): string
    {
        $user = User::query()->firstOrNew(['username' => $username]);
        $user->forceFill(['domain' => $username . '.example.com', 'details' => $details, 'status' => $status])->save();

        return ProjectOverview::status($user, $details);
    }

    private function sampleRun(string $ago, bool $listed): void
    {
        DB::table('project_sample_runs')->insert(['timestamp' => Carbon::now('UTC')->modify($ago)->format('Y-m-d H:i:s'), 'listed' => $listed]);
    }

    private function deployTask(string $username, string $ago, string $jobType = DeployProject::class): void
    {
        // A project's tasks start after its row is stored; a row stored after them takes the name from them.
        User::query()->firstOrNew(['username' => $username])->forceFill(['domain' => $username . '.example.com'])->save();
        $at = Carbon::now('UTC')->modify($ago);
        Task::query()->forceCreate([
            'job_id' => 'job-'.$username,
            'queue' => 'default',
            'job_type' => $jobType,
            'status' => 'completed',
            'username' => $username,
            'queued_at' => $at,
            'started_at' => $at,
            'completed_at' => $at,
        ]);
    }

    private function sampled(string $username, string $ago): void
    {
        DB::table('project_metrics')->insert(['timestamp' => Carbon::now('UTC')->modify($ago)->format('Y-m-d H:i:s'), 'username' => $username, 'cpu_percent' => 1.0]);
    }

    private function sampledInside(string $username, string $ago, ?string $service): void
    {
        DB::table('project_metrics')->insert([
            'timestamp' => Carbon::now('UTC')->modify($ago)->format('Y-m-d H:i:s'),
            'username' => $username,
            'container_id' => substr(hash('sha256', $username . $ago . $service . microtime()), 0, 64),
            'service' => $service,
            'cpu_percent' => 1.0,
        ]);
    }

    private function shipped(string $gitUrl): AppConfig
    {
        $config = AppConfigLocator::findShipped(new LocalAppConfigSource(), $gitUrl);
        $this->assertNotNull($config, $gitUrl);

        return $config;
    }
}
