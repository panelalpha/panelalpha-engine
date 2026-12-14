<?php

namespace Tests\Integration\Git;

use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Http\OutboundUrl;
use App\Lib\Project\ProjectRebuild;
use App\System\Project\Git\CheckoutRedeploy;
use Illuminate\Support\Facades\Queue;
use Tests\Integration\DeployHook\DeployHookTestCase;
use Tests\Integration\DeployHook\SpyCheckoutRedeploy;
use Tests\Support\TestNetwork;

/**
 * A git project whose first deploy failed before its clone (a full disk, a restart) has no checkout: a pull of it
 * deploys it from its repository again instead of failing on "No git repository at path", while a project that
 * served keeps the pull and its refusal.
 */
class GitPullAfterFailedFirstDeployTest extends DeployHookTestCase
{
    use FakesGitHost;

    private const URL = '/api/projects/alice/git/pull';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware();
        config(['app.debug' => false]);
        $this->fakeGitHost();
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
        $this->app->instance(CheckoutRedeploy::class, new SpyCheckoutRedeploy());
    }

    protected function tearDown(): void
    {
        $this->restoreHost();
        OutboundUrl::setResolverForTests(null);
        DeployLogger::deleteUserLogs('alice');

        parent::tearDown();
    }

    public function test_a_pull_without_a_checkout_after_a_failed_first_deploy_queues_a_rebuild(): void
    {
        Queue::fake();
        $this->user('main', ['deployment_status' => 'failed']);
        $this->withoutRepository();

        $response = $this->postJson(self::URL, []);

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.action', ProjectRebuild::REBUILD);
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::REBUILD
            && $job->git === null);
    }

    public function test_a_pull_git_cannot_run_for_after_a_failed_first_deploy_queues_a_rebuild(): void
    {
        Queue::fake();
        $this->user('main', ['deployment_status' => 'failed']);
        $this->respond("'rev-parse' '--is-inside-work-tree'", 1, "service \"dind\" is not running\n");

        $response = $this->postJson(self::URL, ['strategy' => 'force']);

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.action', ProjectRebuild::REBUILD);
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::REBUILD);
        Queue::assertNotPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::GIT_PULL);
    }

    public function test_a_pull_with_a_checkout_after_a_failed_first_deploy_stays_a_pull(): void
    {
        Queue::fake();
        $this->user('main', ['deployment_status' => 'failed']);
        $this->withRepository();
        $this->respond("'ls-remote' '--heads' 'origin' 'refs/heads/main'", 0, str_repeat('a', 40) . "\trefs/heads/main\n");

        $response = $this->postJson(self::URL, []);

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.action', ProjectRebuild::GIT_PULL);
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === ProjectRebuild::GIT_PULL);
    }

    public function test_a_project_that_served_keeps_the_missing_checkout_refusal(): void
    {
        Queue::fake();
        $this->user('main', ['deployment_status' => 'failed', 'deployed_before' => true]);
        $this->withoutRepository();

        $this->postJson(self::URL, [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No git repository at path');
        Queue::assertNothingPushed();
    }
}
