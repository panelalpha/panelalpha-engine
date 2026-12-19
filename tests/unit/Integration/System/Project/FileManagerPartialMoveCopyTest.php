<?php

namespace Tests\Integration\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use App\System\Project\FileManager;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A move of a folder's contents the quota stops, and a copy of a tree deeper than PATH_MAX, ran the broker's scripts
 * for real: mv and cp stopped part-way, left what they had done, and answered with a line for every entry they failed on.
 * The quota is played by an mv first on PATH that moves two entries and fails on the others as a full quota makes it.
 */
class FileManagerPartialMoveCopyTest extends TestCase
{
    private const NAMES = ['one', 'two', 'three', 'four', 'five'];

    private const QUOTA_MV = <<<'SH'
        #!/bin/sh
        if [ "$1" = -t ] && [ "$2" = . ] && [ "$3" = -- ]; then
            shift 3; n=0
            for e; do
                n=$((n + 1))
                if [ "$n" -le 2 ]; then /bin/mv -t . -- "$e"; else echo "mv: cannot overwrite './${e##*/}': Disk quota exceeded" >&2; fi
            done
            exit 1
        fi
        exec /bin/mv "$@"
        SH;

    private string $root;

    private string $home;

    private ?string $path = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('the account runs as this process\'s uid, and root is no account');
        }
        $this->root = (string) realpath(sys_get_temp_dir()) . '/pa-partial-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home';
        mkdir($this->home . '/src', 0777, true);
        mkdir($this->home . '/dst');
        foreach (self::NAMES as $name) {
            file_put_contents($this->home . '/src/' . $name, $name);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
        parent::tearDown();
    }

    public function test_a_move_of_contents_the_quota_stops_is_refused_with_everything_left_in_the_source(): void
    {
        mkdir($this->root . '/bin');
        file_put_contents($this->root . '/bin/mv', self::QUOTA_MV);
        chmod($this->root . '/bin/mv', 0755);
        $this->path = $this->root . '/bin:' . (string) getenv('PATH');

        try {
            $this->fileManager()->moveDirectoryContents('src', 'dst');
            $this->fail('The move answered success');
        } catch (ProblemException $e) {
            $this->assertSame(['dest_path', FileManager::QUOTA_EXCEEDED], [$e->problems[0]['field'], $e->problems[0]['code']]);
        }
        $left = array_values(array_diff((array) scandir($this->home . '/src'), ['.', '..']));
        sort($left);
        $expected = self::NAMES;
        sort($expected);
        $this->assertSame($expected, $left);
        $this->assertSame(['.', '..'], scandir($this->home . '/dst'));
    }

    public function test_a_copy_of_a_tree_deeper_than_path_max_leaves_no_partial_copy_and_a_short_refusal(): void
    {
        $this->plantTree($this->home . '/deep', 25, str_repeat('a', 200));

        try {
            $this->fileManager()->cp('deep', 'copy');
            $this->fail('The copy answered success');
        } catch (ProblemException $e) {
            $this->fail('Unexpected refusal: ' . $e->getMessage());
        } catch (\Exception $e) {
            $this->assertMatchesRegularExpression('/File ?name too long/', $e->getMessage());
            $this->assertLessThan(1000, strlen($e->getMessage()));
        }
        $this->assertFileDoesNotExist($this->home . '/copy');
    }

    /** $levels nested folders named $name below $top, made one level at a time: their path is longer than PATH_MAX. */
    private function plantTree(string $top, int $levels, string $name): void
    {
        $back = (string) getcwd();
        mkdir($top);
        chdir($top);
        try {
            for ($level = 0; $level < $levels; $level++) {
                mkdir($name);
                chdir($name);
            }
            file_put_contents('leaf.txt', 'x');
        } finally {
            chdir($back);
        }
    }

    private function fileManager(): FileManager
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'deploy_strategy' => 'php', 'UID' => (int) getmyuid(), 'GID' => (int) getmygid()]);

        return new FileManager(new Project($this->system(), $model), $this->home . '/.unzip-stage');
    }

    private function system(): System
    {
        return new class ($this->home, $this->path) extends System {
            public function __construct(private string $homeRoot, private ?string $path)
            {
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->homeRoot;
            }

            public function projectDirPath(string $username): string
            {
                return $this->homeRoot . '/engine';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $environment = ['LC_ALL' => 'C'] + ($this->path === null ? [] : ['PATH' => $this->path]);
                $process = new Process(LocalRoot::plain(array_values((array) $cmd)), null, $environment);
                $process->run();

                return $process;
            }
        };
    }
}
