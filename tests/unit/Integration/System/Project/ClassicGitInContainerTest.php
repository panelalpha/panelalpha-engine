<?php

namespace Tests\Integration\System\Project;

use App\Lib\Http\OutboundUrl;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Privileged\RootAccountContainer;
use App\System\Project as ProjectAggregate;
use App\System\Project\Git as ProjectGit;
use App\System\Project\Git\Exception as GitException;
use App\System\Project\PhpHosting;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A classic project's checkout is the tenant's, `.git/config` included, so a hook or `core.fsmonitor` there starts
 * whatever git is told to. Git runs in the project's own container as the account, never as a broker action on the host.
 */
class ClassicGitInContainerTest extends TestCase
{
    private const UID = 1001;

    private const GID = 1002;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        OutboundUrl::setPolicyForTests(null, null);
        parent::tearDown();
    }

    public function test_a_classic_projects_git_runs_in_its_container_as_the_accounts_uid_and_gid(): void
    {
        $system = new GitInContainerSystem();
        $git = $this->git($system);

        $this->assertTrue($git->hasRepository());
        $this->assertSame(['index.php'], $git->trackedAmong(['index.php']));

        $requests = array_values($system->gitRequests());
        $this->assertCount(2, $requests);
        foreach ($requests as $argv) {
            $command = RootAccountContainer::commandOf($argv);
            $this->assertSame(Privileged::accountContainer('alice')->exec($command, self::UID . ':' . self::GID), $argv);
            $this->assertSame('env', $command[0]);
            $this->assertContains('git', $command);
        }
        $this->assertContains('--is-inside-work-tree', RootAccountContainer::commandOf($requests[0]));
        $this->assertContains('ls-files', RootAccountContainer::commandOf($requests[1]));
    }

    public function test_no_classic_git_command_is_a_host_action(): void
    {
        $system = new GitInContainerSystem();
        $git = $this->git($system);

        $git->hasRepository();
        $git->readHeadCommit();
        $git->trackedAmong(['index.php']);

        $this->assertNotSame([], $system->seen);
        foreach ($system->seen as $argv) {
            $this->assertNotContains('--host', $argv, implode(' ', $argv));
            $this->assertStringStartsNotWith('account-git.', (string) LocalRoot::action($argv));
        }
    }

    public function test_a_clone_keeps_the_timeout_the_work_tree_asked_for(): void
    {
        config(['deploy.clone_timeout' => 1234]);
        $system = new GitInContainerSystem();

        $this->git($system)->clone('https://github.com/octocat/Hello-World.git', 'main', null);

        $this->assertSame([1234], $system->gitTimeouts());
    }

    /** The operator's setting lets core fetch from the host; git runs where that network is out of reach. */
    public function test_a_remote_on_a_private_address_is_refused_before_git_runs(): void
    {
        $this->allowPrivateHosts();
        $repo = 'https://git.internal/acme/site.git';
        $stored = ['site_git' => ['public_html' => ['repo_url' => $repo, 'branch' => 'main']]];

        foreach ([
            'connect' => [[], static fn (ProjectGit $git): array => $git->connect($repo, 'main', null)],
            'pull' => [$stored, static fn (ProjectGit $git): array => $git->pull()],
            'push' => [$stored, static fn (ProjectGit $git): array => $git->push()],
            'pull pre-flight' => [$stored, static fn (ProjectGit $git) => $git->assertPullable()],
        ] as $what => [$details, $call]) {
            $system = new GitInContainerSystem();
            try {
                $call($this->git($system, $details));
                $this->fail("{$what} was not refused");
            } catch (GitException $e) {
                $this->assertSame([422, 'git_remote_private'], [$e->httpStatus, $e->problemCode], $what.': '.$e->getMessage());
            }
            $commands = implode("\n", array_map(static fn (array $argv): string => implode(' ', $argv), $system->seen));
            $this->assertDoesNotMatchRegularExpression('/ls-remote|fetch|remote add|set-url/', $commands, $what);
        }
    }

    public function test_a_checkout_on_a_private_remote_moves_to_a_public_one(): void
    {
        $this->allowPrivateHosts();
        $system = new GitInContainerSystem();
        $git = $this->git($system, ['site_git' => ['public_html' => ['repo_url' => 'https://git.internal/acme/site.git', 'branch' => 'main']]]);

        try {
            $git->connect('https://git.example/acme/site.git', 'main', null);
        } catch (\Throwable $e) {
            $this->assertNotSame('git_remote_private', $e instanceof GitException ? $e->problemCode : null, $e->getMessage());
        }

        $this->assertStringContainsString('ls-remote', implode(' ', array_merge(...$system->seen)));
        $this->assertStringContainsString('fetch', implode(' ', array_merge(...$system->seen)));
    }

    private function allowPrivateHosts(): void
    {
        OutboundUrl::setPolicyForTests(true, ['git.internal']);
        OutboundUrl::setResolverForTests(static fn (string $host): array => [
            $host === 'git.internal' ? TestNetwork::private(5) : TestNetwork::routable(4),
        ]);
    }

    /** @param array<string, mixed> $details */
    private function git(GitInContainerSystem $system, array $details = []): ProjectGit
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->domain = 'alice.example.test';
        $model->setDetails(['template' => 'wordpress', 'UID' => self::UID, 'GID' => self::GID] + $details);
        $project = new ProjectAggregate($system, $model);
        $this->assertInstanceOf(PhpHosting::class, $project->runtime());

        return new ProjectGit($project, 'public_html');
    }
}

/** @internal Records every command core hands it, answers git as a checkout of one tracked file would. */
final class GitInContainerSystem extends System
{
    /** @var list<list<string>> */
    public array $seen = [];

    /** @var list<int> */
    public array $timeouts = [];

    public function __construct()
    {
    }

    public function homesDirPath(): string
    {
        return '/nonexistent/pa-classic-git-homes';
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
        $this->seen[] = $argv;
        $this->timeouts[] = $timeout;
        $command = implode(' ', RootAccountContainer::commandOf($argv));

        return match (true) {
            str_contains($command, '--is-inside-work-tree') => "true\n",
            str_contains($command, 'ls-files') => "index.php\n",
            str_contains($command, 'rev-parse HEAD') => "0123456789abcdef0123456789abcdef01234567\n",
            default => '',
        };
    }

    /** @return list<int> */
    public function gitTimeouts(): array
    {
        return array_values(array_intersect_key($this->timeouts, $this->gitRequests()));
    }

    /** @return array<int, list<string>> */
    public function gitRequests(): array
    {
        return array_filter(
            $this->seen,
            static fn (array $argv): bool => ! str_starts_with((string) LocalRoot::action($argv), 'files.'),
        );
    }
}
