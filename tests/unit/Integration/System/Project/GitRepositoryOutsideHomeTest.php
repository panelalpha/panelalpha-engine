<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Project\Git\CouldNotRun;
use App\System\Project\Git\Exception as GitException;
use App\System\Project\Git\WorkTree;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;

/**
 * A checkout inside the home whose `.git` is a link, or a `gitdir:` file, leading to a repository outside the home
 * (another project's, /tmp, the engine's ~/.panelalpha) is refused before git reads or writes that repository.
 */
class GitRepositoryOutsideHomeTest extends TestCase
{
    private string $root;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('the account runs as this process\'s uid, and root is no account');
        }
        if ((new \Symfony\Component\Process\ExecutableFinder())->find('git') === null) {
            $this->markTestSkipped('git is not installed');
        }
        $this->root = (string) realpath(sys_get_temp_dir()) . '/pa-git-outside-' . bin2hex(random_bytes(6));
        $this->home = $this->root . '/home';
        mkdir($this->home . '/public_html', 0777, true);
        mkdir($this->root . '/outside', 0777, true);
        $this->git($this->root . '/outside', 'init', '-q');
        $this->git($this->root . '/outside', 'remote', 'add', 'origin', 'https://example.com/theirs.git');
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
        parent::tearDown();
    }

    public function test_a_git_link_to_a_repository_outside_the_home_is_refused_and_left_as_it_was(): void
    {
        symlink($this->root . '/outside/.git', $this->home . '/public_html/.git');

        $this->assertRefusedAndUntouched(new HostWorkTree($this->home));
    }

    public function test_a_gitdir_file_naming_a_repository_outside_the_home_is_refused(): void
    {
        file_put_contents($this->home . '/public_html/.git', 'gitdir: ' . $this->root . "/outside/.git\n");

        $this->assertRefusedAndUntouched(new HostWorkTree($this->home));
    }

    public function test_a_git_link_into_the_engines_own_folder_is_refused(): void
    {
        mkdir($this->home . '/.panelalpha/repo', 0777, true);
        $this->git($this->home . '/.panelalpha/repo', 'init', '-q');
        symlink($this->home . '/.panelalpha/repo/.git', $this->home . '/public_html/.git');

        $this->assertRefused(fn () => (new HostWorkTree($this->home))->status());
    }

    public function test_a_git_link_to_a_folder_that_is_no_repository_yet_is_refused(): void
    {
        mkdir($this->root . '/empty');
        symlink($this->root . '/empty', $this->home . '/public_html/.git');

        $this->assertRefused(fn () => (new HostWorkTree($this->home))->status());
        $this->assertSame([], array_values(array_diff((array) scandir($this->root . '/empty'), ['.', '..'])));
    }

    public function test_a_repository_inside_the_home_is_read_as_before_also_through_a_link(): void
    {
        $this->git($this->home . '/public_html', 'init', '-q');
        $this->assertTrue((new HostWorkTree($this->home))->status()['repository_exists']);

        mkdir($this->home . '/elsewhere');
        rename($this->home . '/public_html/.git', $this->home . '/elsewhere/.git');
        symlink($this->home . '/elsewhere/.git', $this->home . '/public_html/.git');
        $this->assertTrue((new HostWorkTree($this->home))->status()['repository_exists']);
    }

    public function test_a_root_broker_that_cannot_be_reached_is_no_missing_repository(): void
    {
        $this->git($this->home . '/public_html', 'init', '-q');
        $git = new HostWorkTree($this->home);
        $git->brokerDown = true;

        try {
            $git->status();
            $this->fail('A root broker outage was read as the checkout\'s state');
        } catch (CouldNotRun $e) {
            $this->assertSame(503, $e->httpStatus);
        }
    }

    private function assertRefusedAndUntouched(HostWorkTree $git): void
    {
        $before = (string) file_get_contents($this->root . '/outside/.git/config');

        $this->assertRefused(fn () => $git->status());
        $this->assertRefused(fn () => $git->commits());
        $this->assertRefused(fn () => $git->callExecute($git->exposedCommands()->setOriginUrl('https://example.com/mine.git')));

        $this->assertSame($before, (string) file_get_contents($this->root . '/outside/.git/config'));
        $this->assertSame([], array_values(array_filter($git->ran, fn (string $c): bool => !str_contains($c, 'rev-parse --path-format=absolute'))), 'git ran in the outside repository');
    }

    private function assertRefused(callable $call): void
    {
        try {
            $call();
            $this->fail('git ran on a repository outside the home');
        } catch (GitException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame(WorkTree::OUTSIDE_HOME_CODE, $e->problemCode);
            $this->assertStringNotContainsString($this->root . '/outside', $e->getMessage());
        }
    }

    private function git(string $dir, string ...$args): void
    {
        $process = new Process(['git', '-C', $dir, ...$args]);
        $process->mustRun();
    }
}

/** @internal A checkout at `public_html` of $home whose git runs for real, as on the host. */
final class HostWorkTree extends WorkTree
{
    /** @var list<string> */
    public array $ran = [];

    public bool $brokerDown = false;

    public function __construct(private string $fakeHome)
    {
        $this->absolutePath = $fakeHome . '/public_html';
        $this->pathKey = 'public_html';
    }

    public function callExecute(\App\System\Project\Git\GitCommand $command): string
    {
        return $this->execute($command);
    }

    public function exposedCommands(): \App\System\Project\Git\Commands
    {
        return $this->commands();
    }

    protected function user(): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['UID' => (int) getmyuid(), 'GID' => (int) getmygid()]);

        return $model;
    }

    protected function system(): EngineSystem
    {
        return new class () extends EngineSystem {
            public function __construct()
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(LocalRoot::plain(array_values((array) $cmd)));
                $process->run();

                return $process;
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }
        };
    }

    protected function homeDirPath(): string
    {
        return $this->fakeHome;
    }

    protected function runCommand(array $cmd, int $timeout): string
    {
        $joined = implode(' ', $cmd);
        $this->ran[] = $joined;
        if ($this->brokerDown) {
            throw new \RuntimeException('pa-root: the root broker is not reachable at /run/pa-root.sock: No such file or directory');
        }
        $process = new Process($cmd);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException($process->getErrorOutput());
        }

        return $process->getOutput();
    }

    protected function runQuietCommand(array $cmd, int $timeout): string
    {
        return $this->runCommand($cmd, $timeout);
    }

    protected function runsOnHost(): bool
    {
        return true;
    }
}
