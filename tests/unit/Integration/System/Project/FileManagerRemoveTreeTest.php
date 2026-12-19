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
 * A recursive remove of a tree holding a folder the account cannot empty or list is refused before anything is
 * removed, as the route promises: `rm -r` removed every entry it could first, then failed.
 */
class FileManagerRemoveTreeTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root removes from any folder');
        }
        $this->home = (string) realpath(sys_get_temp_dir()) . '/pa-remove-tree-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/rmtest/sub', 0777, true);
        file_put_contents($this->home . '/rmtest/first.txt', '1');
        file_put_contents($this->home . '/rmtest/second.txt', '2');
    }

    protected function tearDown(): void
    {
        if (! isset($this->home)) {
            parent::tearDown();

            return;
        }
        exec('chmod -R u+rwx ' . escapeshellarg($this->home) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->home));
        parent::tearDown();
    }

    /** @return iterable<string, array{string, int}> */
    public static function closedFolders(): iterable
    {
        yield 'read-only folder' => ['rmtest/ro', 0555];
        yield 'folder with no permissions' => ['rmtest/none', 0000];
        yield 'read-only folder further down' => ['rmtest/sub/ro', 0555];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('closedFolders')]
    public function test_a_tree_with_a_folder_the_account_cannot_empty_is_refused_with_nothing_removed(string $folder, int $mode): void
    {
        mkdir($this->home . '/' . $folder);
        file_put_contents($this->home . '/' . $folder . '/inside.txt', 'x');
        chmod($this->home . '/' . $folder, $mode);

        try {
            $this->fileManager()->remove('rmtest', true);
            $this->fail('The tree was removed in part');
        } catch (ProblemException $e) {
            $this->assertSame('not_writable', $e->problems[0]['code']);
            $this->assertSame('/' . $folder, $e->problems[0]['folder']);
        }
        $this->assertFileExists($this->home . '/rmtest/first.txt');
        $this->assertFileExists($this->home . '/rmtest/second.txt');
    }

    public function test_a_tree_the_account_can_empty_is_still_removed(): void
    {
        $this->fileManager()->remove('rmtest', true);

        $this->assertFileDoesNotExist($this->home . '/rmtest');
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
        return new class ($this->home) extends System {
            public function __construct(private string $homeRoot)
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
                $process = new Process(LocalRoot::plain(array_values((array) $cmd)), null, ['LC_ALL' => 'C']);
                $process->run();

                return $process;
            }
        };
    }
}
