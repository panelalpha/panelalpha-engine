<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use App\System\Project\Git as ProjectGit;
use App\System\Project\Git\Exception as GitException;
use Tests\Support\TestNetwork;
use Tests\TestCase;
use Tests\Support\FakeGitRunner;
use Tests\Support\TestableProjectGit;

class ProjectGitExtendedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
    }

public function test_status_reports_dirty_tree_and_sanitized_remote_url(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'status --porcelain' => " M foo\n",
            'config --get remote.origin.url' => "https://user:x@github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => "origin/main\n",
            'rev-list --count @{upstream}..HEAD' => "2\n",
            'rev-list --count HEAD..@{upstream}' => "1\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->status();

        $this->assertFalse($status['connected']);
        $this->assertTrue($status['repository_exists']);
        $this->assertSame('https://github.com/org/repo.git', $status['remote_url']);
        $this->assertSame('main', $status['branch']);
        $this->assertTrue($status['dirty']);
        $this->assertSame('origin/main', $status['tracking']);
        $this->assertSame(2, $status['commits_ahead']);
        $this->assertSame(1, $status['commits_behind']);
    }

    public function test_status_keeps_the_user_of_an_ssh_remote(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'status --porcelain' => '',
            'config --get remote.origin.url' => "ssh://git@".TestNetwork::private(44).":22277/home/git/r7.git\n",
            'branch --show-current' => "main\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $this->assertSame('ssh://git@'.TestNetwork::private(44).':22277/home/git/r7.git', $git->status()['remote_url']);
    }

    public function test_status_fetch_false_does_not_call_fetch(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'status --porcelain' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => "origin/main\n",
            'rev-list --count @{upstream}..HEAD' => "0\n",
            'rev-list --count HEAD..@{upstream}' => "0\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $git->status(false);

        foreach ($runner->commands as $cmd) {
            $this->assertNotContains('fetch', $cmd);
        }
    }

    public function test_status_fetch_true_fetches_with_token_and_recomputes_counts(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'fetch origin' => '',
            'status --porcelain' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => "origin/main\n",
            'rev-list --count @{upstream}..HEAD' => "3\n",
            'rev-list --count HEAD..@{upstream}' => "0\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->status(true);

        $this->assertTrue($status['connected']);
        $this->assertSame(3, $status['commits_ahead']);
        $this->assertSame(0, $status['commits_behind']);
        $fetchCommands = array_filter($runner->commands, fn (array $cmd) => in_array('fetch', $cmd, true));
        $this->assertCount(1, $fetchCommands);
    }

    public function test_status_fetch_true_requires_connection(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $this->expectException(GitException::class);
        $this->expectExceptionMessage('Git is not connected.');
        $git->status(true);
    }

    public function test_branches_requires_repository(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->failIfContains = ['rev-parse --is-inside-work-tree'];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->branches();
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('No git repository at path', $e->getMessage());
        }
    }

    public function test_branches_lists_local_and_remote_tracking(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $sep = "\x1f";
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'for-each-ref' => implode("\n", [
                "refs/heads/main{$sep}main{$sep}origin/main{$sep}*",
                "refs/heads/feature|x{$sep}feature|x{$sep}{$sep}",
                "refs/remotes/origin/HEAD{$sep}origin/HEAD{$sep}{$sep}",
                "refs/remotes/origin/develop{$sep}origin/develop{$sep}{$sep}",
                "refs/remotes/origin/main{$sep}origin/main{$sep}{$sep}",
            ]) . "\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $branches = $git->branches();

        $this->assertCount(3, $branches);
        $this->assertSame('main', $branches[0]['name']);
        $this->assertTrue($branches[0]['current']);
        $this->assertSame('origin/main', $branches[0]['tracking']);
        $this->assertSame('feature|x', $branches[1]['name']);
        $this->assertFalse($branches[1]['current']);
        $this->assertNull($branches[1]['tracking']);
        $this->assertSame('develop', $branches[2]['name']);
        $this->assertFalse($branches[2]['current']);
        $this->assertSame('origin/develop', $branches[2]['tracking']);
        $this->assertSame(['main', 'feature|x', 'develop'], array_column($branches, 'name'));

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'for-each-ref'));
        $this->assertTrue($this->commandsContain($joined, 'refs/heads/'));
        $this->assertTrue($this->commandsContain($joined, 'refs/remotes/origin/'));
        // for-each-ref uses %xx, not git log pretty-format %xNN.
        $this->assertTrue($this->commandsContain(
            $joined,
            '--format=%(refname)%1f%(refname:short)%1f%(upstream:short)%1f%(HEAD)',
        ));
        $this->assertFalse($this->commandsContain($joined, '%x1f'));
    }

    public function test_branches_lists_every_branch_the_remote_has_not_only_the_fetched_one(): void
    {
        $model = $this->connectedUser();
        $sep = "\x1f";
        $tokens = [];
        $git = $this->testable($model, 'public_html', function (array $cmd, ?string $token) use (&$tokens, $sep): string {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'ls-remote')) {
                $tokens[] = $token;
                $this->assertStringEndsWith('ls-remote --heads origin', $joined);

                return "abc\trefs/heads/main\ndef\trefs/heads/staging\n0a1\trefs/heads/feature/x\n";
            }

            return match (true) {
                str_contains($joined, 'rev-parse --is-inside-work-tree') => "true\n",
                str_contains($joined, 'for-each-ref') => "refs/heads/main{$sep}main{$sep}origin/main{$sep}*\n"
                    . "refs/remotes/origin/main{$sep}origin/main{$sep}{$sep}\n",
                default => '',
            };
        });

        $branches = $git->branches();

        $this->assertSame(['main', 'staging', 'feature/x'], array_column($branches, 'name'));
        $this->assertTrue($branches[0]['current']);
        $this->assertSame('origin/main', $branches[0]['tracking']);
        $this->assertSame(['name' => 'staging', 'current' => false, 'tracking' => 'origin/staging'], $branches[1]);
        $this->assertSame(['pat-secret'], $tokens);
    }

    public function test_branches_of_an_unconnected_checkout_do_not_ask_a_remote(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'for-each-ref' => "refs/heads/main\x1fmain\x1f\x1f*\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $this->assertSame(['main'], array_column($git->branches(), 'name'));
        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'ls-remote'));
    }

    public function test_branches_fall_back_to_local_refs_when_the_remote_cannot_be_asked(): void
    {
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'for-each-ref' => "refs/heads/main\x1fmain\x1forigin/main\x1f*\n",
        ];
        $runner->failIfContains = ['ls-remote'];
        $git = $this->testable($this->connectedUser(), 'public_html', $runner);

        $this->assertSame(['main'], array_column($git->branches(), 'name'));
    }

    public function test_revert_with_no_commits_on_head_throws(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
        ];
        $runner->failIfContains = ['rev-parse --verify HEAD'];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->revert();
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('Nothing to revert', $e->getMessage());
        }
    }

    public function test_revert_succeeds_when_upstream_not_configured(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'rev-parse --verify HEAD' => "abc123\n",
            'reset --hard HEAD' => '',
            'clean -fd' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'status --porcelain' => '',
        ];
        $runner->failIfContains = ['rev-parse --abbrev-ref @{upstream}'];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->revert();

        $this->assertFalse($status['dirty']);
        $this->assertNull($status['tracking']);
    }

public function test_connect_when_origin_mismatches_throws_422(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'config --get remote.origin.url' => "https://github.com/other/repo.git\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->connect('https://github.com/org/repo.git', 'main', null);
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('Remote URL does not match the existing origin.', $e->getMessage());
        }
    }

    public function test_a_refused_connect_over_an_unborn_head_leaves_head_alone(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'branch --show-current' => "master\n",
            'config --get remote.origin.url' => "https://github.com/other/repo.git\n",
        ];
        $runner->failIfContains = ['rev-parse --verify HEAD'];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->connect('https://github.com/octocat/Hello-World', 'no-such-branch', null);
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame('Remote URL does not match the existing origin.', $e->getMessage());
        }

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'symbolic-ref'));
        $this->assertNull($model->getSiteGit('public_html'));
    }

    public function test_connect_over_an_existing_repository_refuses_a_branch_it_is_not_on(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'branch --show-current' => "master\n",
            'rev-parse --verify HEAD' => "abc123\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->connect('https://github.com/octocat/Hello-World', 'no-such-branch', null);
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('on branch master', $e->getMessage());
        }

        $this->assertNull($model->getSiteGit('public_html'));
        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'remote add'));
        $this->assertFalse($this->commandsContain($joined, 'checkout'));
        $this->assertFalse($this->commandsContain($joined, 'reset'));
    }

    public function test_connect_over_an_existing_repository_on_the_same_branch_is_accepted(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'branch --show-current' => "master\n",
            'rev-parse --verify HEAD' => "abc123\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->connect('https://github.com/octocat/Hello-World', 'master', null);

        $this->assertTrue($status['connected']);
        $this->assertSame('master', $model->getSiteGit('public_html')['branch']);
    }

    public function test_connect_over_an_unborn_head_points_it_at_the_requested_branch(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'branch --show-current' => "master\n",
        ];
        $runner->failIfContains = ['rev-parse --verify HEAD'];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->connect('https://github.com/octocat/Hello-World', 'main', null);

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'symbolic-ref HEAD refs/heads/main'));
        $this->assertTrue($this->commandsContain($joined, 'fetch --depth=1 origin main'), 'an empty checkout is synced, not left empty');
        $this->assertTrue($this->commandsContain($joined, 'reset --hard origin/main'));
        $this->assertArrayNotHasKey('sync_error', $status);
        $this->assertSame('main', $model->getSiteGit('public_html')['branch']);
    }

    /** A first connect reads the remote before it makes the checkout, so the read cannot run inside it. */
    public function test_a_first_connect_reads_the_remote_outside_the_checkout_it_has_not_made_yet(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $runner->stdout = ['ls-remote --heads' => "abc\trefs/heads/main\n"];
        $git = $this->testable($model, 'public_html', $runner);
        $runner->failIfContains = ['rev-parse --is-inside-work-tree', $git->absolutePath().' ls-remote'];
        $repo = 'https://github.com/octocat/Hello-World';

        $status = $git->connect($repo, 'main', null);

        $this->assertTrue($status['connected']);
        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertContains(['git', 'ls-remote', '--heads', $repo], $runner->commands);
        $this->assertLessThan($this->commandIndexContaining($joined, ' init'), $this->commandIndexContaining($joined, 'ls-remote'));
    }

    /** A connect sent without a token uses the stored one throughout: the read, the fetch, and what it keeps. */
    public function test_a_connect_without_a_token_fetches_and_keeps_the_token_it_read_the_remote_with(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $repo = 'https://github.com/octocat/Hello-World';
        $model->putSiteGit('public_html', ['repo_url' => $repo, 'branch' => 'main', 'token' => 'pat-stored']);
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'branch --show-current' => "main\n",
            'config --get remote.origin.url' => $repo."\n",
            'ls-remote --heads' => "abc\trefs/heads/main\n",
        ];
        $runner->failIfContains = ['rev-parse --verify HEAD'];
        $tokens = [];
        $git = $this->testable($model, 'public_html', function (array $cmd, ?string $token, int $timeout = 600) use ($runner, &$tokens): string {
            $tokens[implode(' ', $cmd)] = $token;

            return $runner->run($cmd, $token, $timeout);
        });

        $git->connect($repo, 'main', null);

        $this->assertSame('pat-stored', $tokens["git ls-remote --heads {$repo}"]);
        $fetch = array_values(array_filter(array_keys($tokens), fn (string $cmd): bool => str_contains($cmd, 'fetch --depth=1 origin main')));
        $this->assertCount(1, $fetch);
        $this->assertSame('pat-stored', $tokens[$fetch[0]]);
        $this->assertSame('pat-stored', $model->getSiteGit('public_html')['token']);
    }

    /** An empty token is the caller clearing it: nothing stored is used, and nothing stays. */
    public function test_a_connect_with_an_empty_token_clears_the_stored_one(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $repo = 'https://github.com/octocat/Hello-World';
        $model->putSiteGit('public_html', ['repo_url' => $repo, 'branch' => 'main', 'token' => 'pat-stored']);
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'branch --show-current' => "main\n",
            'rev-parse --verify HEAD' => "abc123\n",
            'config --get remote.origin.url' => $repo."\n",
        ];
        $tokens = [];
        $git = $this->testable($model, 'public_html', function (array $cmd, ?string $token, int $timeout = 600) use ($runner, &$tokens): string {
            $tokens[implode(' ', $cmd)] = $token;

            return $runner->run($cmd, $token, $timeout);
        });

        $git->connect($repo, 'main', '');

        $this->assertSame('', $tokens["git ls-remote --heads {$repo}"]);
        $this->assertNull($model->getSiteGit('public_html')['token']);
    }

    public function test_disconnect_removes_site_git_and_remote(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'status --porcelain' => '',
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => '',
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->disconnect();

        $this->assertNull($model->getSiteGit('public_html'));
        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'remote remove'));
        $this->assertFalse($status['connected']);
    }

    public function test_connect_repair_reinits_from_stored_site_git(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'status --porcelain' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => '',
            'ls-remote --heads' => "abc\trefs/heads/main\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $git->connect('', '', null, true);

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $lsRemoteIndex = $this->commandIndexContaining($joined, 'ls-remote');
        $initIndex = $this->commandIndexContaining($joined, 'init');
        $this->assertNotFalse($lsRemoteIndex);
        $this->assertNotFalse($initIndex);
        $this->assertLessThan($initIndex, $lsRemoteIndex);
        $this->assertTrue($this->commandsContain($joined, 'remote add'));
        $this->assertStringContainsString('https://github.com/org/repo.git', implode("\n", $joined));
    }

    /** A repair left HEAD unborn: the next deploy failed and a revert found nothing to revert. */
    public function test_connect_repair_puts_the_kept_files_on_the_fetched_branch(): void
    {
        $runner = $this->repairRunner();
        $git = $this->testable($this->repairModel(), 'public_html', $runner);

        $status = $git->connect('', '', null, true);

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $remoteAdd = $this->commandIndexContaining($joined, 'remote add');
        $fetch = $this->commandIndexContaining($joined, 'fetch --depth=1 origin main');
        $reset = $this->commandIndexContaining($joined, 'reset --quiet origin/main');
        $upstream = $this->commandIndexContaining($joined, 'branch --set-upstream-to=origin/main main');
        $this->assertNotFalse($fetch);
        $this->assertNotFalse($reset);
        $this->assertNotFalse($upstream);
        $this->assertLessThan($fetch, $remoteAdd);
        $this->assertLessThan($reset, $fetch);
        $this->assertLessThan($upstream, $reset);
        $this->assertFalse($this->commandsContain($joined, 'reset --hard'));
        $this->assertFalse($this->commandsContain($joined, 'clean -fd'));
        $this->assertArrayNotHasKey('sync_error', $status);
    }

    /** A fetch that fails still leaves the checkout connected, and says the files have no commit to compare with. */
    public function test_connect_repair_whose_fetch_fails_says_so(): void
    {
        $model = $this->repairModel();
        $runner = $this->repairRunner();
        $runner->failIfContains = ['fetch --depth=1'];
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->connect('', '', null, true);

        $this->assertStringStartsWith('Repaired, but fetching main failed', $status['sync_error'] ?? '');
        $this->assertSame('https://github.com/org/repo.git', $model->getSiteGit('public_html')['repo_url'] ?? null);
        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'reset --'));
    }

    private function repairModel(): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => ['repo_url' => 'https://github.com/org/repo.git', 'branch' => 'main', 'token' => null],
            ],
        ];

        return $model;
    }

    private function repairRunner(): FakeGitRunner
    {
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'status --porcelain' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => '',
            'ls-remote --heads' => "abc\trefs/heads/main\n",
        ];

        return $runner;
    }

    public function test_connect_repair_failed_ls_remote_does_not_init(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->failIfContains = ['ls-remote'];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->connect('', '', null, true);
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('git_repository_unreadable', $e->problemCode);
        }

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'ls-remote'));
        $this->assertFalse($this->commandsContain($joined, 'init'));
        $this->assertFalse($this->commandsContain($joined, 'remote add'));
    }

    public function test_connect_repair_when_repo_exists_throws_422(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
        ];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->connect('', '', null, true);
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('Local git repository already exists.', $e->getMessage());
        }
    }

    public function test_disconnect_when_not_connected_throws_422(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->disconnect();
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('Git is not connected.', $e->getMessage());
        }
    }

    public function test_update_credentials_updates_token_without_touching_origin(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'old-token',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = [
            'rev-parse --is-inside-work-tree' => "true\n",
            'status --porcelain' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => '',
        ];
        $git = $this->testable($model, 'public_html', $runner);

        $git->updateCredentials('new-token');

        $site = $model->getSiteGit('public_html');
        $this->assertSame('new-token', $site['token']);
        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'remote set-url'));
    }

    public function test_update_credentials_omit_leaves_token_unchanged(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout();
        $git = $this->testable($model, 'public_html', $runner);

        $git->updateCredentials(null, false);

        $site = $model->getSiteGit('public_html');
        $this->assertSame('pat-secret', $site['token']);
    }

    public function test_update_credentials_null_clears_token(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout();
        $git = $this->testable($model, 'public_html', $runner);

        $git->updateCredentials(null, true);

        $site = $model->getSiteGit('public_html');
        $this->assertNull($site['token']);
    }

public function test_pull_ff_refused_by_git_never_restores_the_backup(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'status --porcelain' => " M foo.txt\n",
        ]);
        $runner->failIfContains = ['merge --ff-only'];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->pull();
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertStringContainsString('merge --ff-only', $e->getMessage());
        }

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, ' reset '));
        $this->assertFalse($this->commandsContain($joined, 'clean -fd'));
    }

    public function test_pull_skips_backup_when_head_is_unborn(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout();
        $runner->failIfContains = ['rev-parse --verify HEAD'];
        $git = $this->testable($model, 'public_html', $runner);

        $git->pull();

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'update-ref refs/panelalpha/backup'));
        $this->assertTrue($this->commandsContain($joined, 'merge --ff-only'));
    }

    public function test_pull_push_first_contains_merge(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'status --porcelain' => " M foo\n",
            'rev-list --count HEAD..@{upstream}' => "1\n",
        ]);
        $git = $this->testable($model, 'public_html', $runner);

        $git->pull(ProjectGit::STRATEGY_PUSH_FIRST);

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'merge'));
    }

    public function test_pull_push_first_restores_backup_when_merge_fails(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'status --porcelain' => " M foo\n",
            'rev-list --count HEAD..@{upstream}' => "1\n",
        ]);
        $runner->failIfContains = ['merge origin/main'];
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->pull(ProjectGit::STRATEGY_PUSH_FIRST);
            $this->fail('Expected GitException');
        } catch (GitException) {
            // Expected.
        }

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $mergeIndex = $this->commandIndexContaining($joined, 'merge origin/main');
        $workTreeIndex = $this->commandIndexContaining($joined, 'reset --keep abc123');
        $headIndex = $this->commandIndexContaining($joined, 'reset --quiet abc123');
        $this->assertNotFalse($mergeIndex);
        $this->assertNotFalse($workTreeIndex);
        $this->assertNotFalse($headIndex);
        $this->assertLessThan($workTreeIndex, $mergeIndex);
        $this->assertLessThan($headIndex, $workTreeIndex);
        $this->assertFalse($this->commandsContain($joined, 'reset --hard'));
        $this->assertFalse($this->commandsContain($joined, 'clean -fd'));
    }

public function test_change_branch_when_dirty_throws_without_reset(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'status --porcelain' => " M x\n",
        ]);
        $git = $this->testable($model, 'public_html', $runner);

        try {
            $git->changeBranch('develop');
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('Working tree is dirty: local changes at x. Nothing was changed. Commit and push them, or remove them, before changing the branch.', $e->getMessage());
        }

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertFalse($this->commandsContain($joined, 'checkout -B'));
        $this->assertFalse($this->commandsContain($joined, 'reset --hard origin/develop'));
    }

    public function test_change_branch_checks_out_new_branch(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout();
        $git = $this->testable($model, 'public_html', $runner);

        $git->changeBranch('develop');

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'checkout -B develop origin/develop'));
        $this->assertFalse($this->commandsContain($joined, 'reset --hard'));
        $site = $model->getSiteGit('public_html');
        $this->assertSame('develop', $site['branch']);
    }

public function test_push_when_clean_and_ahead_pushes_without_commit(): void
    {
        $model = $this->connectedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'status --porcelain' => '',
            'rev-list --count @{upstream}..HEAD' => "2\n",
        ]);
        $git = $this->testable($model, 'public_html', $runner);

        $status = $git->push();

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'push origin'));
        $this->assertFalse($this->commandsContain($joined, 'commit -m'));
        $this->assertArrayNotHasKey('nothing_to_push', $status);
    }

/** The documented refusal: a deploy-managed checkout is not pushed by hand. */
public function test_push_on_deploy_managed_path_is_refused(): void
{
    $model = $this->deployManagedUser();
    $runner = new FakeGitRunner();
    $runner->stdout = $this->connectedRepoStdout([
        'status --porcelain' => " M foo\n",
        'rev-list --count @{upstream}..HEAD' => "2\n",
    ]);
    $git = $this->testable($model, 'project', $runner);

    try {
        $git->push();
        $this->fail('Expected GitException');
    } catch (\App\System\Project\Git\Exception $e) {
        $this->assertSame('Git is managed by deploy.', $e->getMessage());
    }

    $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
    $this->assertFalse($this->commandsContain($joined, 'push origin'), 'nothing was pushed');
    $this->assertFalse($this->commandsContain($joined, 'commit -m'), 'and nothing was committed');
}

    public function test_revert_on_deploy_managed_path_resets_hard(): void
    {
        $model = $this->deployManagedUser();
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout();
        $git = $this->testable($model, 'project', $runner);

        $git->revert();

        $joined = array_map(fn (array $cmd) => implode(' ', $cmd), $runner->commands);
        $this->assertTrue($this->commandsContain($joined, 'reset --hard HEAD'));
        $this->assertTrue($this->commandsContain($joined, 'clean -fd'));
    }

    /**
     * The checkout is a depth-1 clone, so the parent a revert names is not in it. The ref is fetched
     * before the checkout is reset, and only the ref: the rest of the history stays out.
     */
    public function test_revert_to_a_commit_the_shallow_clone_lacks_fetches_it_first(): void
    {
        $parent = str_repeat('a1b2c3d4', 5);
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'rev-parse --is-shallow-repository' => "true\n",
            "fetch --depth=1 origin {$parent}" => '',
        ]);
        $haveParent = false;
        $commands = [];
        $execute = function (array $argv, ?string $token, int $timeout = 600) use ($runner, $parent, &$haveParent, &$commands): string {
            $joined = implode(' ', $argv);
            $commands[] = $joined;
            if (str_contains($joined, "{$parent}^{commit}")) {
                if (! $haveParent) {
                    throw new GitException('fatal: bad object '.$parent, 400);
                }

                return $parent."\n";
            }
            if (str_contains($joined, "fetch --depth=1 origin {$parent}")) {
                $haveParent = true;

                return '';
            }

            return $runner->run($argv, $token, $timeout);
        };
        $git = $this->testable($this->deployManagedUser(), 'project', $execute);

        $git->revert($parent);

        $this->assertTrue($haveParent, 'the parent commit was fetched');
        $this->assertTrue($this->commandsContain($commands, "fetch --depth=1 origin {$parent}"));
        $this->assertTrue($this->commandsContain($commands, "reset --hard {$parent}"));
        $this->assertFalse($this->commandsContain($commands, '--unshallow'), 'the whole history was not needed');
    }

    /**
     * The commit fetched alone is a root of its own in the shallow clone, unrelated to origin/main for git. Once the
     * checkout is reset, the whole history is fetched, which joins them.
     */
    public function test_a_revert_on_a_shallow_clone_joins_the_fetched_commit_to_its_branch(): void
    {
        $parent = str_repeat('c0ffee12', 5);
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'rev-parse --is-shallow-repository' => "true\n",
        ]);
        $haveParent = false;
        $whole = false;
        $commands = [];
        $execute = function (array $argv, ?string $token, int $timeout = 600) use ($runner, $parent, &$haveParent, &$whole, &$commands): string {
            $joined = implode(' ', $argv);
            $commands[] = $joined;
            if (str_contains($joined, "{$parent}^{commit}")) {
                if (! $haveParent) {
                    throw new GitException('fatal: bad object '.$parent, 400);
                }

                return $parent."\n";
            }
            if (str_contains($joined, "fetch --depth=1 origin {$parent}")) {
                $haveParent = true;

                return '';
            }
            if (str_contains($joined, 'merge-base --is-ancestor HEAD origin/main') && ! $whole) {
                throw new GitException('', 400);
            }
            if (str_contains($joined, 'fetch --unshallow --tags origin')) {
                $whole = true;

                return '';
            }

            return $runner->run($argv, $token, $timeout);
        };
        $git = $this->testable($this->deployManagedUser(), 'project', $execute);

        $git->revert($parent);

        $this->assertTrue($whole, 'the whole history was fetched');
        $reset = array_key_first(array_filter($commands, fn (string $c): bool => str_contains($c, "reset --hard {$parent}")));
        $unshallow = array_key_first(array_filter($commands, fn (string $c): bool => str_contains($c, 'fetch --unshallow')));
        $this->assertIsInt($reset);
        $this->assertGreaterThan($reset, $unshallow, 'after the checkout was reset to the commit');
    }

    /** A checkout a revert left split from its branch is joined on its next fast-forward pull. */
    public function test_an_ff_pull_on_a_shallow_checkout_split_from_its_branch_joins_them_first(): void
    {
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'rev-parse --is-shallow-repository' => "true\n",
        ]);
        $whole = false;
        $commands = [];
        $execute = function (array $argv, ?string $token, int $timeout = 600) use ($runner, &$whole, &$commands): string {
            $joined = implode(' ', $argv);
            $commands[] = $joined;
            if (! $whole && str_contains($joined, 'merge-base --is-ancestor HEAD origin/main')) {
                throw new GitException('', 400);
            }
            if (! $whole && str_contains($joined, 'merge --ff-only')) {
                throw new GitException('fatal: Not possible to fast-forward, aborting.', 400);
            }
            if (str_contains($joined, 'fetch --unshallow --tags origin')) {
                $whole = true;

                return '';
            }

            return $runner->run($argv, $token, $timeout);
        };
        $git = $this->testable($this->connectedUser(), 'public_html', $execute);

        $git->pull();

        $this->assertTrue($whole, 'the whole history was fetched before the fast-forward');
        $this->assertTrue($this->commandsContain($commands, 'merge --ff-only'));
    }

    /** A host that refuses a fetch by an unadvertised commit still reaches it on the whole branch history. */
    public function test_a_shallow_fetch_of_the_ref_falls_back_to_the_whole_history(): void
    {
        $parent = str_repeat('beef1234', 5);
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'rev-parse --is-shallow-repository' => "true\n",
            'fetch --unshallow --tags origin' => '',
        ]);
        $runner->failIfContains = ["fetch --depth=1 origin {$parent}"];
        $haveParent = false;
        $commands = [];
        $execute = function (array $argv, ?string $token, int $timeout = 600) use ($runner, $parent, &$haveParent, &$commands): string {
            $joined = implode(' ', $argv);
            $commands[] = $joined;
            if (str_contains($joined, "{$parent}^{commit}")) {
                if (! $haveParent) {
                    throw new GitException('fatal: bad object '.$parent, 400);
                }

                return $parent."\n";
            }
            if (str_contains($joined, 'fetch --unshallow --tags origin')) {
                $haveParent = true;

                return '';
            }

            return $runner->run($argv, $token, $timeout);
        };
        $git = $this->testable($this->deployManagedUser(), 'project', $execute);

        $git->assertRevertable($parent);

        $this->assertTrue($haveParent);
        $this->assertTrue($this->commandsContain($commands, '--unshallow'));
    }

    /** A commit the clone does not hold and the remote cannot supply is still the documented 422. */
    public function test_revert_to_a_ref_both_the_checkout_and_the_remote_lack_is_refused(): void
    {
        $missing = str_repeat('deadbeef', 5);
        $runner = new FakeGitRunner();
        $runner->stdout = $this->connectedRepoStdout([
            'rev-parse --is-shallow-repository' => "true\n",
        ]);
        $runner->failIfContains = ["{$missing}^{commit}", "fetch --depth=1 origin {$missing}"];
        $commands = [];
        $execute = function (array $argv, ?string $token, int $timeout = 600) use ($runner, &$commands): string {
            $commands[] = implode(' ', $argv);

            return $runner->run($argv, $token, $timeout);
        };
        $git = $this->testable($this->deployManagedUser(), 'project', $execute);

        try {
            $git->assertRevertable($missing);
            $this->fail('Expected GitException');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('git_ref_not_found', $e->problemCode);
            $this->assertSame("No commit named '{$missing}' in this checkout.", $e->getMessage());
        }
    }

public function test_clone_shallow_omits_branch_when_null(): void
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $runner = new FakeGitRunner();
        $git = $this->testable($model, 'project', $runner);

        $git->clone('https://github.com/org/repo.git', null, null);

        $this->assertSame(
            [
                'git',
                '-c',
                'safe.directory=/home/alice/project',
                'clone',
                '--depth=1',
                'https://github.com/org/repo.git',
                '/home/alice/project',
            ],
            $runner->commands[0]
        );
    }

    /**
     * @param (callable(list<string>, ?string, int): string)|FakeGitRunner $execute
     */
    private function testable(
        ModelsUser $model,
        string $path,
        $execute,
        ?string $absolutePathOverride = null,
    ): TestableProjectGit {
        return new TestableProjectGit(new Project(new System(), $model), $path, $execute, $absolutePathOverride);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function connectedRepoStdout(array $overrides = []): array
    {
        return array_merge([
            'rev-parse --is-inside-work-tree' => "true\n",
            'rev-parse --verify HEAD' => "abc123\n",
            'rev-parse --verify --end-of-options origin/main' => "abc123\n",
            'rev-parse --verify --end-of-options origin/develop' => "abc123\n",
            'fetch origin' => '',
            'status --porcelain' => '',
            'config --get remote.origin.url' => "https://github.com/org/repo.git\n",
            'branch --show-current' => "main\n",
            'rev-parse --abbrev-ref @{upstream}' => "origin/main\n",
            'rev-list --count @{upstream}..HEAD' => "0\n",
            'rev-list --count HEAD..@{upstream}' => "0\n",
            'update-ref refs/panelalpha/backup' => '',
            'branch --set-upstream-to=origin/main main' => '',
            'branch --set-upstream-to=origin/develop develop' => '',
            'reset --hard origin/main' => '',
            'merge --ff-only' => '',
            'checkout -B' => '',
            'clean -fd' => '',
            'config --get user.name' => "Alice\n",
            'config --get user.email' => "alice@example.com\n",
            'add -A' => '',
            'commit -m' => '',
            'push origin' => '',
            'merge origin/main' => '',
        ], $overrides);
    }

    private function connectedUser(): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->domain = 'example.com';
        $model->details = [
            'site_git' => [
                'public_html' => [
                    'repo_url' => 'https://github.com/org/repo.git',
                    'branch' => 'main',
                    'token' => 'pat-secret',
                ],
            ],
        ];

        return $model;
    }

    private function deployManagedUser(): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->details = [
            'git_repo' => 'https://github.com/org/repo.git',
            'git_branch' => 'main',
            'git_token' => 'deploy-secret',
            'template' => 'dind',
        ];

        return $model;
    }

    /**
     * @param list<string> $commands
     */
    private function commandIndexContaining(array $commands, string $needle): int|false
    {
        foreach ($commands as $index => $cmd) {
            if (str_contains($cmd, $needle)) {
                return $index;
            }
        }

        return false;
    }

    /**
     * @param list<string> $commands
     */
    private function commandsContain(array $commands, string $needle): bool
    {
        foreach ($commands as $cmd) {
            if (str_contains($cmd, $needle)) {
                return true;
            }
        }

        return false;
    }
}
