<?php

namespace Tests\Integration\System\Project;

use App\Lib\Deploy\AccountHomeRead;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use App\System\Project\Git\Exception as GitException;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProjectGit;
use Tests\TestCase;

/**
 * A PHP hosting checkout connected to a repository without an index.html keeps the page its document root started
 * with, untracked. That page is the Engine's, so it neither marks the checkout dirty nor blocks a branch change; an
 * edited one, or any other untracked file, still does. A real repository with a real local remote.
 */
class GitBranchChangeOverPlaceholderTest extends TestCase
{
    private const PLACEHOLDER = "<h1> shop.example.test </h1>\n";

    private string $root;

    private string $origin;

    private string $checkout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-branch-placeholder-'.bin2hex(random_bytes(6));
        $this->origin = $this->root.'/origin.git';
        $this->checkout = $this->root.'/home/alice/public_html';
        mkdir($this->checkout, 0777, true);
        AccountHomeRead::useHomesDir($this->root.'/home');
        $this->withAReadmeOnMainAndAnIndexOnTest();
        $this->connectedOverThePlaceholder();
    }

    protected function tearDown(): void
    {
        AccountHomeRead::useHomesDir(null);
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_the_untouched_placeholder_does_not_make_the_checkout_dirty(): void
    {
        $this->assertFalse($this->git()->status()['dirty']);
    }

    public function test_the_branch_changes_over_the_untouched_placeholder(): void
    {
        $status = $this->git()->changeBranch('test');

        $this->assertSame('test', $status['branch']);
        $this->assertSame("test\n", file_get_contents($this->checkout.'/index.html'), 'the new branch\'s index.html did not arrive');
        $this->assertFalse($status['dirty']);
    }

    public function test_an_edited_placeholder_still_refuses_the_change(): void
    {
        file_put_contents($this->checkout.'/index.html', "<h1> shop.example.test </h1>\n<p>Opening soon</p>\n");

        $this->assertRefused('index.html');
        $this->assertSame("<h1> shop.example.test </h1>\n<p>Opening soon</p>\n", file_get_contents($this->checkout.'/index.html'));
    }

    public function test_another_untracked_file_beside_the_placeholder_still_refuses_the_change(): void
    {
        file_put_contents($this->checkout.'/upload.zip', "not the repository's\n");

        $this->assertRefused('upload.zip');
        $this->assertSame(self::PLACEHOLDER, file_get_contents($this->checkout.'/index.html'));
        $this->assertTrue($this->git()->status()['dirty']);
    }

    private function assertRefused(string $path): void
    {
        try {
            $this->git()->changeBranch('test');
            $this->fail('A change over local changes must be refused.');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringStartsWith('Working tree is dirty', $e->getMessage());
            $this->assertStringContainsString($path, $e->getMessage());
        }

        $this->assertSame('main', trim($this->command(['git', '-C', $this->checkout, 'branch', '--show-current'])));
    }

    private function withAReadmeOnMainAndAnIndexOnTest(): void
    {
        $seed = $this->root.'/seed';
        mkdir($seed, 0777, true);
        $this->command(['git', 'init', '--quiet', '--initial-branch=main', $seed]);
        file_put_contents($seed.'/README', "Hello\n");
        $this->commit($seed, 'main');

        $this->command(['git', 'init', '--quiet', '--bare', '--initial-branch=main', $this->origin]);
        $this->command(['git', '-C', $seed, 'remote', 'add', 'origin', $this->origin]);
        $this->command(['git', '-C', $seed, 'push', '--quiet', 'origin', 'main']);

        $this->command(['git', '-C', $seed, 'checkout', '--quiet', '-b', 'test']);
        file_put_contents($seed.'/index.html', "test\n");
        $this->commit($seed, 'test');
        $this->command(['git', '-C', $seed, 'push', '--quiet', 'origin', 'test']);
    }

    private function connectedOverThePlaceholder(): void
    {
        file_put_contents($this->checkout.'/index.html', self::PLACEHOLDER);
        $this->command(['git', '-C', $this->checkout, 'init', '--quiet', '--initial-branch=main']);
        $this->command(['git', '-C', $this->checkout, 'remote', 'add', 'origin', $this->origin]);
        $this->command(['git', '-C', $this->checkout, 'fetch', '--quiet', 'origin', 'main']);
        $this->command(['git', '-C', $this->checkout, 'reset', '--quiet', '--hard', 'origin/main']);
        $this->command(['git', '-C', $this->checkout, 'branch', '--quiet', '--set-upstream-to=origin/main']);
    }

    private function git(): TestableProjectGit
    {
        $execute = fn (array $command, ?string $token, int $timeout): string => $this->command($command, $timeout);

        return new TestableProjectGit(new Project($this->system(), $this->connectedUser()), 'public_html', $execute);
    }

    private function connectedUser(): ModelsUser
    {
        $model = new ModelsUser;
        $model->username = 'alice';
        $model->setDetails([
            'template' => 'php',
            'site_git' => ['public_html' => ['repo_url' => $this->origin, 'branch' => 'main']],
        ]);

        return $model;
    }

    private function system(): System
    {
        $root = $this->root;

        return new class($root) extends System
        {
            public function __construct(private string $root) {}

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }
        };
    }

    /**
     * @param  list<string>  $command
     */
    private function command(array $command, int $timeout = 60): string
    {
        $process = new Process($command, $this->root, ['GIT_CONFIG_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0']);
        $process->setTimeout($timeout);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new GitException(trim($process->getErrorOutput() ?: $process->getOutput()), 400);
        }

        return $process->getOutput();
    }

    private function commit(string $workTree, string $message): void
    {
        $this->command(['git', '-C', $workTree, 'add', '--all']);
        $this->command([
            'git', '-C', $workTree,
            '-c', 'user.name=Alice', '-c', 'user.email=alice@example.com',
            'commit', '--quiet', '--message', $message,
        ]);
    }
}
