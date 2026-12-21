<?php

namespace Tests\Integration\Git;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Http\OutboundUrl;
use App\Models\User;
use App\System\Project\Git\CheckoutRedeploy;
use Tests\Support\TestNetwork;
use Tests\Integration\DeployHook\DeployHookTestCase;
use Tests\Integration\DeployHook\SpyCheckoutRedeploy;

/**
 * Site Git of a classic project, through the API: every git command is an exec in the project's own container as the
 * account's uid and gid, the same argv a DinD account's shell runs, and none is a broker action on the host.
 */
class ClassicSiteGitTest extends DeployHookTestCase
{
    use FakesGitHost;

    private const URL = '/api/projects/alice/git';
    private const REPO = 'https://github.com/octocat/Hello-World.git';
    private const IN_CONTAINER = 'pa-root account-container.exec -- alice 1001:1002 ';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware();
        config(['app.debug' => false]);
        $this->fakeGitHost();
        $this->app->instance(CheckoutRedeploy::class, new SpyCheckoutRedeploy());
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
    }

    protected function tearDown(): void
    {
        $this->restoreHost();
        OutboundUrl::setResolverForTests(null);
        DeployLogger::deleteUserLogs('alice');

        parent::tearDown();
    }

    public function test_a_classic_pull_runs_every_git_command_in_the_projects_container(): void
    {
        $this->classicUser(siteGit: true);
        $this->withClassicRepository();

        $this->postJson(self::URL . '/pull', ['path' => 'public_html', 'strategy' => 'force'])->assertStatus(200);

        $this->assertRunsInTheContainer();
        $this->assertNotSame([], $this->remoteCalls());
        foreach ($this->remoteCalls() as $call) {
            $this->assertStringContainsString('http.followRedirects=false', $call);
            $this->assertStringNotContainsString('curloptResolve', $call);
        }
    }

    public function test_a_classic_connect_runs_every_git_command_in_the_projects_container(): void
    {
        $this->classicUser(siteGit: false);
        $this->respond('rev-parse --is-inside-work-tree', 128, "fatal: not a git repository\n");
        $this->respond('remote get-url', 0, self::REPO . "\n");

        $this->postJson(self::URL . '/connect', ['path' => 'public_html', 'repo_url' => self::REPO, 'branch' => 'main'])
            ->assertStatus(200);

        $this->assertRunsInTheContainer();
        $this->assertTrue($this->called('ls-remote --heads ' . self::REPO));
    }

    public function test_a_classic_branch_listing_runs_in_the_projects_container(): void
    {
        $this->classicUser(siteGit: true);
        $this->withClassicRepository();

        $this->getJson(self::URL . '/branches?path=public_html')->assertStatus(200);

        $this->assertRunsInTheContainer();
    }

    public function test_a_classic_status_in_a_stopped_container_is_a_503_naming_it(): void
    {
        $this->classicUser(siteGit: true);
        $stopped = 'container alice is not running';
        $this->respond('rev-parse --is-inside-work-tree', 1, $stopped . "\n");

        $response = $this->getJson(self::URL . '/status?path=public_html');

        $response->assertStatus(503);
        $this->assertSame(
            json_encode(['message' => "Git could not run: the project's container is not running ({$stopped})"]),
            $response->getContent(),
        );
        $this->assertRunsInTheContainer();
    }

    private function classicUser(bool $siteGit): User
    {
        $user = $this->user('main', ['template' => 'wordpress', 'git_repo' => '', 'git_branch' => null, 'UID' => 1001, 'GID' => 1002]);
        if ($siteGit) {
            $user->putSiteGit('public_html', ['repo_url' => self::REPO, 'branch' => 'main', 'token' => null]);
        }

        return $user;
    }

    /** A classic command reaches the shim as plain argv, a DinD one quoted for the account's shell. */
    private function withClassicRepository(): void
    {
        $this->respond('rev-parse --is-inside-work-tree', 0, "true\n");
        $this->respond('remote get-url', 0, self::REPO . "\n");
    }

    private function assertRunsInTheContainer(): void
    {
        $this->assertNotSame([], $this->gitCalls());
        foreach ($this->gitCalls() as $call) {
            $this->assertStringStartsWith(self::IN_CONTAINER, $call);
            $this->assertStringContainsString(' git ', $call);
        }
        $this->assertFalse($this->called('account-git.'));
        $this->assertFalse($this->called('--host account-git'));
    }

    /**
     * Every git command goes out with its transport policy, whoever runs it.
     *
     * @return list<string>
     */
    private function gitCalls(): array
    {
        return array_values(array_filter($this->calls(), static fn (string $call): bool => str_contains($call, 'GIT_ALLOW_PROTOCOL=')));
    }

    /** @return list<string> */
    private function remoteCalls(): array
    {
        return array_values(array_filter(
            $this->gitCalls(),
            static fn (string $call): bool => preg_match("/(^|[\\s'])(fetch|ls-remote)(\$|[\\s'])/", $call) === 1,
        ));
    }
}
