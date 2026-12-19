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
 * The account swaps a folder for a link out of the home after the confinement check and before the write, the folder
 * made or the move: the command itself refuses it, with `outside_home`, and nothing lands outside the home.
 */
class FileManagerSwappedFolderTest extends TestCase
{
    private string $root;

    private string $home;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('the account runs as this process\'s uid, and root is no account');
        }
        $this->root = (string) realpath(sys_get_temp_dir()) . '/pa-swapped-folder-' . bin2hex(random_bytes(4));
        $this->home = $this->root . '/home';
        $this->outside = $this->root . '/outside';
        mkdir($this->home . '/race', 0777, true);
        mkdir($this->outside);
        file_put_contents($this->home . '/file.txt', 'mine');
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
        parent::tearDown();
    }

    public function test_put_contents_does_not_write_through_a_folder_swapped_after_the_check(): void
    {
        $this->assertRefusedAfterSwapBefore('account.writeCopy', fn (FileManager $files) => $files->putContents('race/win.txt', 'RACEWIN'));
    }

    public function test_mkdir_does_not_make_a_folder_through_a_folder_swapped_after_the_check(): void
    {
        $this->assertRefusedAfterSwapBefore('account.makeFolder', fn (FileManager $files) => $files->mkdir('race/new', true));
    }

    public function test_mv_does_not_move_into_a_folder_swapped_after_the_check(): void
    {
        $this->assertRefusedAfterSwapBefore('account.moveEntry', fn (FileManager $files) => $files->mv('file.txt', 'race/file.txt'));
        $this->assertFileExists($this->home . '/file.txt');
    }

    public function test_cp_does_not_copy_into_a_folder_swapped_after_the_check(): void
    {
        $this->assertRefusedAfterSwapBefore('account.copyEntry', fn (FileManager $files) => $files->cp('file.txt', 'race/'));
    }

    public function test_move_contents_does_not_move_into_a_folder_swapped_after_the_check(): void
    {
        mkdir($this->home . '/src');
        file_put_contents($this->home . '/src/a.txt', 'a');

        $this->assertRefusedAfterSwapBefore('account.moveEntriesInto', fn (FileManager $files) => $files->moveDirectoryContents('src', 'race'));
        $this->assertFileExists($this->home . '/src/a.txt');
    }

    private function assertRefusedAfterSwapBefore(string $action, callable $operation): void
    {
        $files = new FileManager(new Project($this->systemSwappingBefore($action), $this->user()), $this->root . '/.unzip-stage');

        try {
            $operation($files);
            $this->fail("{$action} ran through a folder swapped for a link out of the home");
        } catch (ProblemException $e) {
            $this->assertSame('outside_home', $e->problems[0]['code']);
        }
        $this->assertTrue(is_link($this->home . '/race'), "{$action} was never asked");
        $this->assertSame([], array_values(array_diff((array) scandir($this->outside), ['.', '..'])));
    }

    private function user(): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'deploy_strategy' => 'php', 'UID' => (int) getmyuid(), 'GID' => (int) getmygid()]);

        return $model;
    }

    private function systemSwappingBefore(string $action): System
    {
        return new class ($this->home, $this->outside, $action) extends System {
            public function __construct(private string $homeRoot, private string $outside, private string $swapBefore)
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
                $argv = array_values((array) $cmd);
                if (LocalRoot::action($argv) === $this->swapBefore && !is_link($this->homeRoot . '/race')) {
                    rename($this->homeRoot . '/race', $this->homeRoot . '/race.real');
                    symlink($this->outside, $this->homeRoot . '/race');
                }
                $process = new Process(LocalRoot::plain($argv), null, ['LC_ALL' => 'C']);
                $process->run();

                return $process;
            }
        };
    }
}
