<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Project\Git\Exception as GitException;
use App\System\Project\Git\WorkTree;
use Tests\TestCase;

/**
 * A suspended project takes no writes, and a git read that fetches writes its checkout's .git (FETCH_HEAD, refs, the
 * shallow file): `status?fetch=true` answers what the checkout has without fetching, a commit listing of a branch the
 * checkout lacks is refused, and a listing never deepens the shallow history.
 */
class GitSuspendedReadsTest extends TestCase
{
    public function test_a_status_with_fetch_reads_the_checkout_and_fetches_nothing(): void
    {
        $git = new SuspendedReadsWorkTree($this->user('suspended'));

        $this->assertTrue($git->status(true)['repository_exists']);
        $this->assertSame([], $git->ranMatching('fetch'));
    }

    public function test_a_status_without_fetch_still_reads_the_checkout(): void
    {
        $git = new SuspendedReadsWorkTree($this->user('suspended'));

        $this->assertTrue($git->status()['repository_exists']);
        $this->assertSame([], $git->ranMatching('fetch'));
    }

    public function test_listing_a_branch_the_checkout_lacks_is_refused_and_fetches_nothing(): void
    {
        $git = new SuspendedReadsWorkTree($this->user('suspended'));

        $this->assertSuspendedRefusal(fn () => $git->commits(5, 'feature'));
        $this->assertSame([], $git->ranMatching('fetch'));
    }

    public function test_a_listing_of_a_shallow_checkout_does_not_deepen_it(): void
    {
        $git = new SuspendedReadsWorkTree($this->user('suspended'));

        $this->assertCount(1, $git->commits(5));
        $this->assertSame([], $git->ranMatching('fetch'));
    }

    public function test_an_active_project_still_fetches_for_a_status_with_fetch(): void
    {
        $git = new SuspendedReadsWorkTree($this->user('active'));

        $git->status(true);
        $this->assertNotSame([], $git->ranMatching('fetch'));
    }

    private function assertSuspendedRefusal(callable $read): void
    {
        try {
            $read();
            $this->fail('A suspended project\'s checkout was read with a fetch.');
        } catch (GitException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('project_suspended', $e->problemCode);
        }
    }

    private function user(string $status): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->status = $status;
        $model->details = ['site_git' => ['public_html' => [
            'repo_url' => 'https://github.com/org/repo.git',
            'branch' => 'main',
        ]]];

        return $model;
    }
}

/** @internal A connected, shallow checkout with one commit on main, whose git answers from a script. */
final class SuspendedReadsWorkTree extends WorkTree
{
    /** @var list<string> */
    public array $ran = [];

    public function __construct(private ModelsUser $model)
    {
        $this->absolutePath = sys_get_temp_dir() . '/pa-git-suspended-' . bin2hex(random_bytes(6)) . '/public_html';
        $this->pathKey = 'public_html';
    }

    /** @return list<string> */
    public function ranMatching(string $word): array
    {
        return array_values(array_filter($this->ran, fn (string $c): bool => preg_match('/ ' . preg_quote($word, '/') . '( |$)/', $c) === 1));
    }

    protected function user(): ModelsUser
    {
        return $this->model;
    }

    protected function system(): EngineSystem
    {
        return new class () extends EngineSystem {
            public function __construct()
            {
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }
        };
    }

    protected function homeDirPath(): string
    {
        return dirname($this->absolutePath);
    }

    protected function runCommand(array $cmd, int $timeout): string
    {
        $joined = implode(' ', $cmd);
        $this->ran[] = $joined;

        return match (true) {
            str_contains($joined, '--is-inside-work-tree') => "true\n",
            str_contains($joined, '--is-shallow-repository') => "true\n",
            str_contains($joined, 'feature^{commit}') => throw new \RuntimeException('fatal: Needed a single revision'),
            str_contains($joined, ' log ') => "0d2f3a4b5c6d7e8f90a1b2c3d4e5f60718293a4b\x1f0d2f3a4\x1fInitial\x1fJane\x1f2026-12-18T10:00:00+00:00\n",
            str_contains($joined, '--show-current'), str_contains($joined, '--abbrev-ref HEAD') => "main\n",
            default => '',
        };
    }

    protected function runQuietCommand(array $cmd, int $timeout): string
    {
        return $this->runCommand($cmd, $timeout);
    }

    protected function runsOnHost(): bool
    {
        return false;
    }
}
