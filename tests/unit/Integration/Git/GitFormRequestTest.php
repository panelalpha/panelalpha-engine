<?php

namespace Tests\Integration\Git;

use App\Http\Requests\Git\GitChangeBranchRequest;
use App\Http\Requests\Git\GitCommitsRequest;
use App\Http\Requests\Git\GitConnectRequest;
use App\Http\Requests\Git\GitPathRequest;
use App\Http\Requests\Git\GitPullRequest;
use App\Http\Requests\Git\GitRevertRequest;
use App\Http\Requests\Git\GitStatusRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class GitFormRequestTest extends TestCase
{
    /** @param array<string, mixed> $payload */
    private function fails(array $payload, string $requestClass): bool
    {
        /** @var FormRequest $request */
        $request = new $requestClass;
        $validator = Validator::make($payload, $request->rules());
        if (method_exists($request, 'withValidator')) {
            $request->withValidator($validator);
        }

        return $validator->fails();
    }

    public function test_missing_path_passes(): void
    {
        $this->assertFalse($this->fails([], GitPathRequest::class));
        $this->assertFalse($this->fails(['branch' => 'main'], GitPathRequest::class));
        $this->assertFalse($this->fails(['path' => ''], GitPathRequest::class));
        $this->assertFalse($this->fails(['path' => null], GitPathRequest::class));
        $this->assertFalse($this->fails(['fetch' => true], GitStatusRequest::class));
    }

    /** engine#848: no upper bound let `git log -n 1000000` build the whole history in core's memory. */
    public function test_the_commits_limit_has_an_upper_bound(): void
    {
        $request = new GitCommitsRequest;

        $this->assertFalse($this->fails(['limit' => 1000], $request::class));
        $this->assertTrue($this->fails(['limit' => 1001], $request::class));
        $this->assertTrue($this->fails(['limit' => 0], $request::class));
        $this->assertTrue($this->fails(['limit' => -5], $request::class));
    }

    public function test_invalid_pull_strategy_fails(): void
    {
        $this->assertTrue($this->fails([
            'path' => 'public_html',
            'strategy' => 'rebase',
        ], GitPullRequest::class));
    }

    public function test_ssh_auth_type_fails_on_connect(): void
    {
        $this->assertTrue($this->fails([
            'path' => 'public_html',
            'repo_url' => 'https://github.com/example/repo.git',
            'branch' => 'main',
            'auth_type' => 'ssh',
        ], GitConnectRequest::class));
    }

    public function test_force_strategy_passes(): void
    {
        $this->assertFalse($this->fails([
            'path' => 'public_html',
            'strategy' => 'force',
        ], GitPullRequest::class));
    }

    public function test_ff_strategy_passes(): void
    {
        $this->assertFalse($this->fails([
            'path' => 'public_html',
            'strategy' => 'ff',
        ], GitPullRequest::class));
    }

    public function test_invalid_branch_name_fails_on_change_branch(): void
    {
        $this->assertTrue($this->fails([
            'branch' => '--output=/tmp/x',
        ], GitChangeBranchRequest::class));
    }

    public function test_every_git_request_refuses_an_invalid_ref_name_and_takes_a_valid_one(): void
    {
        $connect = ['repo_url' => 'https://github.com/o/r'];
        foreach ([
            [GitCommitsRequest::class, 'branch', []],
            [GitConnectRequest::class, 'branch', $connect],
            [GitRevertRequest::class, 'ref', []],
        ] as [$class, $field, $base]) {
            $this->assertTrue($this->fails([...$base, $field => 'a..b'], $class), $class);
            $this->assertFalse($this->fails([...$base, $field => 'feature/x'], $class), $class);
        }
        $this->assertFalse($this->fails(['ref' => 'HEAD'], GitRevertRequest::class));
    }

    public function test_connect_refuses_a_repository_url_with_credentials_in_it(): void
    {
        foreach (['https://user:secret@github.com/o/r', 'https://ghp_token@github.com/o/r'] as $url) {
            $this->assertTrue($this->fails(['repo_url' => $url, 'branch' => 'main'], GitConnectRequest::class), $url);
        }
        $this->assertFalse($this->fails(['repo_url' => 'https://github.com/o/r', 'branch' => 'main'], GitConnectRequest::class));
        $this->assertFalse($this->fails(['repo_url' => 'git@github.com:o/r.git', 'branch' => 'main'], GitConnectRequest::class));
    }

    public function test_connect_and_branch_change_refuse_a_branch_with_shell_metacharacters(): void
    {
        $connect = ['repo_url' => 'https://github.com/o/r'];

        $this->assertTrue($this->fails([...$connect, 'branch' => 'main;id'], GitConnectRequest::class));
        $this->assertTrue($this->fails(['branch' => 'main$(id)'], GitChangeBranchRequest::class));
        $this->assertFalse($this->fails(['branch' => 'release/1.2'], GitChangeBranchRequest::class));
    }

    public function test_fetch_query_string_true_passes(): void
    {
        $this->assertFalse($this->fails([
            'path' => 'public_html',
            'fetch' => 'true',
        ], GitStatusRequest::class));
    }

    public function test_fetch_query_string_false_passes(): void
    {
        $this->assertFalse($this->fails([
            'fetch' => 'false',
        ], GitStatusRequest::class));
    }

    public function test_fetch_query_string_banana_fails(): void
    {
        $this->assertTrue($this->fails([
            'fetch' => 'banana',
        ], GitStatusRequest::class));
    }
}
