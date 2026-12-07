<?php

namespace Tests\Unit\System\Project;

use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Project\Git\Exception as GitException;
use App\System\Project\Git\WorkTree;
use PHPUnit\Framework\TestCase;

/**
 * A git host that cuts the connection instead of answering is the network, not the repository: the clone is retried
 * once, from the empty directory the first attempt found.
 */
class GitCloneCutConnectionTest extends TestCase
{
    private const CUT = "Cloning into '/home/alice/project'...\n"
        ."fatal: unable to access 'https://github.com/MickyGX/curatorr/': Send failure: Connection reset by peer";

    public function test_a_cut_connection_is_cleared_and_retried_once(): void
    {
        $git = new CutConnectionWorkTree(['fail' => self::CUT]);

        $git->clone('https://github.com/MickyGX/curatorr.git', null, null);

        $this->assertCount(2, $git->commands);
        $this->assertSame('files.emptyDirectory', $git->filesActions[0] ?? null);
        $this->assertSame($git->projectDir(), $git->emptiedDirs[0] ?? null);
    }

    public function test_a_cut_on_both_attempts_fails_after_the_second(): void
    {
        $git = new CutConnectionWorkTree(['fail' => self::CUT, 'attempts' => 2]);

        $this->expectException(GitException::class);
        $this->expectExceptionMessage('Connection reset by peer');

        try {
            $git->clone('https://github.com/MickyGX/curatorr.git', null, null);
        } finally {
            $this->assertCount(2, $git->commands);
        }
    }

    public function test_an_answer_about_the_repository_is_not_retried(): void
    {
        $git = new CutConnectionWorkTree([
            'fail' => "fatal: repository 'https://github.com/MickyGX/curatorr/' not found",
        ]);

        try {
            $git->clone('https://github.com/MickyGX/curatorr.git', null, null);
            $this->fail('A refusal must not be retried.');
        } catch (GitException) {
            $this->assertCount(1, $git->commands);
            $this->assertSame([], $git->filesActions);
        }
    }

    public function test_a_target_outside_the_account_home_is_never_emptied(): void
    {
        $git = new CutConnectionWorkTree(['fail' => self::CUT]);

        $git->clone('https://github.com/MickyGX/curatorr.git', null, null, '/tmp/elsewhere');

        $this->assertCount(2, $git->commands);
        $this->assertSame([], $git->emptiedDirs);
    }
}

/** @internal A WorkTree whose git runs fail the way a cut connection does. */
final class CutConnectionWorkTree extends WorkTree
{
    /** @var list<list<string>> */
    public array $commands = [];

    /** @var list<string> */
    public array $filesActions = [];

    /** @var list<string> */
    public array $emptiedDirs = [];

    private int $attempts = 0;

    /** @param array{fail: string, attempts?: int} $behaviour */
    public function __construct(private readonly array $behaviour)
    {
        $this->absolutePath = sys_get_temp_dir() . '/pa-git-cut-' . bin2hex(random_bytes(6)) . '/project';
        $this->pathKey = 'project';
    }

    public function projectDir(): string
    {
        return $this->absolutePath;
    }

    protected function user(): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';

        return $model;
    }

    protected function system(): EngineSystem
    {
        return new class($this) extends EngineSystem
        {
            public function __construct(private readonly CutConnectionWorkTree $tree) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $parts = is_array($cmd) ? $cmd : [$cmd];
                foreach ($parts as $part) {
                    if (is_string($part) && in_array($part, ['files.emptyDirectory', 'files.makeDirectories'], true)) {
                        $this->tree->filesActions[] = $part;
                    }
                }
                if (in_array('files.emptyDirectory', $parts, true)) {
                    $this->tree->emptiedDirs[] = (string) end($parts);
                }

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
        $this->commands[] = $cmd;

        if (++$this->attempts <= ($this->behaviour['attempts'] ?? 1)) {
            throw new GitException($this->behaviour['fail'], 400);
        }

        return '';
    }

    protected function runQuietCommand(array $cmd, int $timeout): string
    {
        $this->commands[] = $cmd;

        return '';
    }

    protected function runsOnHost(): bool
    {
        return false;
    }
}
