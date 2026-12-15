<?php

namespace Tests\Integration\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\FileManager;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * The file API's writes run as the account, never as root: root follows a
 * symlink the account planted (`~/x -> /etc/cron.d/x`, or into another
 * account's home) and writes and chowns the file wherever it points.
 */
class FileManagerWritesAsAccountTest extends TestCase
{
    private string $homeDir;

    /** @var list<list<string>> */
    private array $commands = [];

    /** The largest file, in 512-byte blocks, a command may write (`ulimit -f`); null for no limit. */
    private ?int $fileSizeBlocks = null;

    /** When set, the account's write of a staged copy fails as cat does on a full quota. */
    public static bool $quotaFull = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->homeDir = sys_get_temp_dir() . '/pa-writes-' . bin2hex(random_bytes(4));
        mkdir($this->homeDir, 0777, true);
        $this->commands = [];
        $this->fileSizeBlocks = null;
        self::$quotaFull = false;
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->homeDir));
        parent::tearDown();
    }

    public function test_put_contents_writes_as_the_account(): void
    {
        $this->files()->putContents('site/index.html', 'hello');

        $this->assertSame('hello', file_get_contents($this->homeDir . '/site/index.html'));
        $this->assertAllAsAccount();
    }

    public function test_put_contents_replaces_an_existing_file(): void
    {
        mkdir($this->homeDir . '/site');
        file_put_contents($this->homeDir . '/site/index.html', 'old and longer');
        chmod($this->homeDir . '/site/index.html', 0644);

        $this->files()->putContents('site/index.html', 'new');

        $this->assertSame('new', file_get_contents($this->homeDir . '/site/index.html'));
        $this->assertSame('0644', substr(sprintf('%o', fileperms($this->homeDir . '/site/index.html')), -4));
    }

    /** A write keeps the file's mode: a 0600 file stays private, a script keeps its exec bit. */
    public function test_a_write_over_a_file_keeps_its_mode_and_a_new_file_is_0644(): void
    {
        mkdir($this->homeDir . '/site');
        file_put_contents($this->homeDir . '/site/secret.txt', 'old');
        chmod($this->homeDir . '/site/secret.txt', 0600);
        file_put_contents($this->homeDir . '/site/run.sh', 'old');
        chmod($this->homeDir . '/site/run.sh', 0755);
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, 'uploaded');

        try {
            $files = $this->files();
            $files->putContents('site/secret.txt', 'new');
            $files->moveUploadedFile('site', new UploadedFile($tmp, 'run.sh', null, null, true));
            $files->putContents('site/fresh.txt', 'new');
        } finally {
            @unlink($tmp);
        }

        $this->assertSame('new', file_get_contents($this->homeDir . '/site/secret.txt'));
        $this->assertSame('uploaded', file_get_contents($this->homeDir . '/site/run.sh'));
        clearstatcache();
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->homeDir . '/site/secret.txt')), -4));
        $this->assertSame('0755', substr(sprintf('%o', fileperms($this->homeDir . '/site/run.sh')), -4));
        $this->assertSame('0644', substr(sprintf('%o', fileperms($this->homeDir . '/site/fresh.txt')), -4));
    }

    /** A write onto a folder is refused without `sh` or `mv` words or the host path. */
    public function test_a_write_onto_a_folder_is_refused_on_its_field_and_the_folder_kept(): void
    {
        mkdir($this->homeDir . '/site/fx', 0777, true);
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, 'uploaded');
        $writes = [
            'put-contents' => ['path', fn (FileManager $files) => $files->putContents('site/fx', 'x')],
            'upload' => ['file', fn (FileManager $files) => $files->moveUploadedFile('site', new UploadedFile($tmp, 'fx', null, null, true))],
        ];

        try {
            foreach ($writes as $what => [$field, $write]) {
                try {
                    $write($this->files());
                    $this->fail("{$what} onto a folder succeeded");
                } catch (ProblemException $e) {
                    $this->assertSame(422, $e->status, $what);
                    $this->assertSame($field, $e->problems[0]['field'], $what);
                    $this->assertSame('is_a_directory', $e->problems[0]['code'], $what);
                    $this->assertSame('/site/fx is a folder, so no file was written there: choose another name.', $e->problems[0]['message'], $what);
                } catch (\Exception $e) {
                    $this->fail("{$what} answered with the shell's words: " . $e->getMessage());
                }
            }
        } finally {
            @unlink($tmp);
        }

        $this->assertSame(['.', '..'], scandir($this->homeDir . '/site/fx'));
        $this->assertSame(['.', '..', 'fx'], scandir($this->homeDir . '/site'));
    }

    public function test_mkdir_runs_as_the_account(): void
    {
        $files = $this->files();
        $files->mkdir('a');
        $files->mkdir('b/c/d', true);

        $this->assertDirectoryExists($this->homeDir . '/a');
        $this->assertDirectoryExists($this->homeDir . '/b/c/d');
        $this->assertAllAsAccount();
    }

    public function test_an_upload_is_written_as_the_account(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, 'uploaded');
        chmod($tmp, 0600);
        $upload = new UploadedFile($tmp, 'photo.jpg', null, null, true);

        $this->files()->moveUploadedFile('media/new', $upload);

        $this->assertSame('uploaded', file_get_contents($this->homeDir . '/media/new/photo.jpg'));
        $this->assertAllAsAccount();
        @unlink($tmp);
    }

    /**
     * PHP's multipart parser keeps only the part after the last `/` or `\`, so an upload that sent a folder
     * part must not replace the file of the shortened name.
     */
    public function test_an_upload_whose_name_carries_a_folder_part_is_refused_and_the_other_file_kept(): void
    {
        mkdir($this->homeDir . '/media');
        file_put_contents($this->homeDir . '/media/photo.jpg', 'mine');
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, 'theirs');

        try {
            foreach (['sub\\photo.jpg', 'sub/photo.jpg', 'C:\\tmp\\photo.jpg'] as $sent) {
                $upload = new UploadedFile($tmp, $sent, null, null, true);
                $this->assertNotSame($upload->getClientOriginalName(), $upload->getClientOriginalPath(), $sent);

                try {
                    $this->files()->moveUploadedFile('media', $upload);
                    $this->fail(sprintf(
                        '%s was written; photo.jpg now holds %s',
                        $sent,
                        file_get_contents($this->homeDir . '/media/photo.jpg'),
                    ));
                } catch (ProblemException $e) {
                    $this->assertSame(422, $e->status, $sent);
                    $this->assertSame('file', $e->problems[0]['field'], $sent);
                    $this->assertSame('file_name_changed', $e->problems[0]['code'], $sent);
                    $this->assertStringContainsString($upload->getClientOriginalPath(), $e->problems[0]['message'], $sent);
                    $this->assertStringContainsString($upload->getClientOriginalName(), $e->problems[0]['message'], $sent);
                }
            }
        } finally {
            @unlink($tmp);
        }

        $this->assertSame('mine', file_get_contents($this->homeDir . '/media/photo.jpg'));
        $this->assertSame(['.', '..', 'photo.jpg'], scandir($this->homeDir . '/media'));
    }

    /**
     * A write the disk quota stops part way (here a file size limit, which fails the same write) must leave the old
     * file as it was and give back what the partial copy took, not truncate the file and fill the quota with a stub.
     */
    public function test_a_write_that_fails_part_way_keeps_the_old_file_and_leaves_nothing_behind(): void
    {
        mkdir($this->homeDir . '/site');
        file_put_contents($this->homeDir . '/site/index.html', 'old');
        $this->fileSizeBlocks = 8;

        $refused = null;
        try {
            $this->files()->putContents('site/index.html', str_repeat('x', 100_000));
        } catch (\Exception $e) {
            $refused = $e;
        }

        $this->assertNotNull($refused, 'a write past the limit succeeded');

        $this->assertSame('old', file_get_contents($this->homeDir . '/site/index.html'));
        $this->assertSame(['.', '..', 'index.html'], scandir($this->homeDir . '/site'));
    }

    public function test_an_upload_that_fails_part_way_keeps_the_old_file_and_leaves_nothing_behind(): void
    {
        mkdir($this->homeDir . '/media');
        file_put_contents($this->homeDir . '/media/photo.jpg', 'old');
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, str_repeat('x', 100_000));
        $this->fileSizeBlocks = 8;

        $refused = null;
        try {
            $this->files()->moveUploadedFile('media', new UploadedFile($tmp, 'photo.jpg', null, null, true));
        } catch (\Exception $e) {
            $refused = $e;
        } finally {
            @unlink($tmp);
        }

        $this->assertNotNull($refused, 'an upload past the limit succeeded');

        $this->assertSame('old', file_get_contents($this->homeDir . '/media/photo.jpg'));
        $this->assertSame(['.', '..', 'photo.jpg'], scandir($this->homeDir . '/media'));
    }

    public function test_a_write_through_a_link_inside_the_home_replaces_the_file_it_points_to_and_keeps_the_link(): void
    {
        file_put_contents($this->homeDir . '/real.txt', 'old');
        symlink('real.txt', $this->homeDir . '/link.txt');

        $this->files()->putContents('link.txt', 'new');

        $this->assertTrue(is_link($this->homeDir . '/link.txt'));
        $this->assertSame('new', file_get_contents($this->homeDir . '/real.txt'));
    }

    /** A link the account planted must not carry a write out of its home. */
    public function test_a_write_through_a_link_out_of_the_home_is_refused(): void
    {
        $outside = $this->homeDir . '.outside';
        mkdir($outside);
        try {
            symlink($outside . '/probe', $this->homeDir . '/filelink');
            symlink($outside, $this->homeDir . '/dirlink');
            file_put_contents($this->homeDir . '/mine.txt', 'mine');
            $files = $this->files();

            $refused = [
                'put-contents through a file link' => fn () => $files->putContents('filelink', 'x'),
                'put-contents through a directory link' => fn () => $files->putContents('dirlink/probe', 'x'),
                'mkdir' => fn () => $files->mkdir('dirlink/made', true),
                'upload' => fn () => $files->moveUploadedFile('dirlink', $this->upload()),
                'cp' => fn () => $files->cp('mine.txt', 'dirlink/copied'),
                'mv' => fn () => $files->mv('mine.txt', 'dirlink/moved'),
                'chmod' => fn () => $files->chmod('filelink', '0777'),
            ];
            foreach ($refused as $what => $call) {
                try {
                    $call();
                    $this->fail("{$what} was not refused");
                } catch (ProblemException $e) {
                    $this->assertSame('outside_home', $e->problems[0]['code'], $what);
                    $this->assertStringContainsString('resolves outside the project home', $e->getMessage(), $what);
                    $this->assertStringNotContainsString('exit code', $e->getMessage(), $what);
                }
            }

            $this->assertSame(['.', '..'], scandir($outside), 'nothing was written outside the home');
            $this->assertFileExists($this->homeDir . '/mine.txt');
        } finally {
            exec('rm -rf ' . escapeshellarg($outside));
        }
    }

    /** cp copies one level of a folder into itself before it fails, and each retry nested it once more. */
    public function test_a_folder_copied_into_itself_is_refused_before_anything_is_copied(): void
    {
        mkdir($this->homeDir . '/site/sub', 0777, true);
        file_put_contents($this->homeDir . '/site/a.txt', 'a');
        $files = $this->files();

        foreach (['site', 'site/', 'site/site', 'site/sub/', '/site/sub/deeper'] as $dest) {
            try {
                $files->cp('site', $dest);
                $this->fail("copying site to {$dest} was not refused");
            } catch (ProblemException $e) {
                $this->assertSame('dest_path', $e->problems[0]['field'], $dest);
                $this->assertSame('destination_inside_source', $e->problems[0]['code'], $dest);
                $this->assertSame('Cannot copy /site into itself: choose a destination outside it.', $e->problems[0]['message'], $dest);
            }
        }
        $this->assertSame(['.', '..', 'a.txt', 'sub'], scandir($this->homeDir . '/site'));
        $this->assertSame(['.', '..'], scandir($this->homeDir . '/site/sub'));

        // A sibling whose name only starts with the source's is not inside it.
        $files->cp('site', 'site2');
        $this->assertSame('a', file_get_contents($this->homeDir . '/site2/a.txt'));
        $this->assertAllAsAccount();
    }

    public function test_links_inside_the_home_and_removing_a_link_still_work(): void
    {
        mkdir($this->homeDir . '/real');
        symlink($this->homeDir . '/real', $this->homeDir . '/inner');
        symlink('/etc/hostname', $this->homeDir . '/away');
        $files = $this->files();

        $files->putContents('inner/index.html', 'hi');
        $this->assertSame('hi', file_get_contents($this->homeDir . '/real/index.html'));

        // rm takes the link itself, wherever it points.
        $files->remove('away');
        $this->assertFalse(is_link($this->homeDir . '/away'));
        $this->assertFileExists('/etc/hostname');
    }

    /** A classic project's home belongs to root: an upload to `/` must be refused on `path`, not with a shell error. */
    public function test_an_upload_into_a_folder_the_account_cannot_write_to_is_refused_on_path(): void
    {
        $this->assertRefusedAsNotWritable('', '/', fn (FileManager $files) => $files->moveUploadedFile('/', $this->upload()));
    }

    /** The folder that is missing is named, not the root-owned home above it that only refused to make it. */
    public function test_an_upload_into_a_missing_folder_below_one_the_account_cannot_write_to_is_refused_on_path(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root writes to a 0555 directory.');
        }
        chmod($this->homeDir, 0555);
        try {
            $this->files()->moveUploadedFile('media/new', $this->upload());
            $this->fail('a file was written into a folder the account cannot create');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('path', $e->problems[0]['field']);
            $this->assertSame('folder_missing', $e->problems[0]['code']);
            $this->assertSame('/media', $e->problems[0]['folder']);
            $this->assertSame(
                "/media/new/photo.jpg cannot be written: /media does not exist. / is not a folder the project's account can create it in.",
                $e->problems[0]['message'],
            );
        } finally {
            chmod($this->homeDir, 0755);
        }
        $this->assertDirectoryDoesNotExist($this->homeDir.'/media');
    }

    public function test_a_write_into_a_folder_the_account_cannot_write_to_is_refused_on_path(): void
    {
        mkdir($this->homeDir . '/locked');
        $this->assertRefusedAsNotWritable('/locked', '/locked', fn (FileManager $files) => $files->putContents('locked/index.html', 'x'));
    }

    public function test_a_mkdir_in_a_folder_the_account_cannot_write_to_is_refused_on_path(): void
    {
        $this->assertRefusedAsNotWritable('', '/', fn (FileManager $files) => $files->mkdir('blog'), created: '/blog');
    }

    /** The folder named is the one that exists and is refused, not the missing one above the new folder. */
    public function test_a_mkdir_with_parents_below_a_folder_the_account_cannot_write_to_is_refused_on_path(): void
    {
        $this->assertRefusedAsNotWritable('', '/', fn (FileManager $files) => $files->mkdir('media/new', true), created: '/media/new');

        mkdir($this->homeDir . '/locked');
        $this->assertRefusedAsNotWritable('/locked', '/locked', fn (FileManager $files) => $files->mkdir('locked/media/new', true), created: '/locked/media/new');
    }

    public function test_a_mkdir_with_parents_of_a_folder_that_exists_still_succeeds_in_a_folder_it_cannot_write_to(): void
    {
        mkdir($this->homeDir . '/site');
        chmod($this->homeDir, 0555);
        try {
            $this->files()->mkdir('site', true);
        } finally {
            chmod($this->homeDir, 0755);
        }

        $this->assertDirectoryExists($this->homeDir . '/site');
    }

    public function test_a_file_the_account_can_write_is_still_replaced_in_a_folder_it_cannot_write_to(): void
    {
        file_put_contents($this->homeDir . '/mine.txt', 'old');
        chmod($this->homeDir, 0555);
        try {
            $this->files()->putContents('mine.txt', 'new');
        } finally {
            chmod($this->homeDir, 0755);
        }

        $this->assertSame('new', file_get_contents($this->homeDir . '/mine.txt'));
    }

    /** The quota counts blocks and inodes alike: either one full stops the write, told in the project's terms. */
    public function test_a_write_stopped_by_the_quota_is_refused_as_disk_quota_exceeded(): void
    {
        mkdir($this->homeDir . '/site');
        self::$quotaFull = true;
        $writes = [
            'put-contents' => fn (FileManager $files) => $files->putContents('site/big.bin', 'x'),
            'upload' => fn (FileManager $files) => $files->moveUploadedFile('site', $this->upload()),
        ];

        foreach ($writes as $what => $write) {
            try {
                $write($this->files());
                $this->fail("{$what} succeeded on a full quota");
            } catch (ProblemException $e) {
                $this->assertSame('disk_quota_exceeded', $e->problems[0]['code'], $what);
                $this->assertStringContainsString('disk space or file limit', $e->problems[0]['message'], $what);
                $this->assertStringNotContainsString('pa-put-', $e->problems[0]['message'], $what);
                $this->assertStringNotContainsString($this->homeDir, $e->problems[0]['message'], $what);
            } catch (\Exception $e) {
                $this->fail("{$what} answered with the shell's words: " . $e->getMessage());
            }
        }
    }

    /** A mkdir names the folder it was asked for as well as the one refused, $created. */
    private function assertRefusedAsNotWritable(string $locked, string $named, callable $write, ?string $created = null): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root writes to a 0555 directory.');
        }
        chmod($this->homeDir . $locked, 0555);
        try {
            $write($this->files());
            $this->fail('a file was written into a folder the account cannot write to');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('path', $e->problems[0]['field']);
            $this->assertSame('not_writable', $e->problems[0]['code']);
            $this->assertSame(
                $created === null
                    ? "{$named} is not a folder the project's account can write to: choose a folder inside the project."
                    : "{$created} cannot be created: {$named} is not a folder the project's account can write to.",
                $e->problems[0]['message'],
            );
        } finally {
            chmod($this->homeDir . $locked, 0755);
        }
        $this->assertSame([], glob($this->homeDir . $locked . '/{photo.jpg,index.html,media,blog}', GLOB_BRACE) ?: []);
    }

    private function upload(): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, 'uploaded');

        return new UploadedFile($tmp, 'photo.jpg', null, null, true);
    }

    private function assertAllAsAccount(): void
    {
        $this->assertNotSame([], $this->commands);
        foreach ($this->commands as $argv) {
            $this->assertTrue(self::asTheAccount($argv), 'ran as root: ' . implode(' ', $argv));
        }
    }

    /**
     * @param list<string> $argv
     */
    public static function asTheAccount(array $argv): bool
    {
        return str_starts_with((string) LocalRoot::action($argv), 'account.')
            && array_slice(LocalRoot::values($argv), 0, 2) === ['1001', '1001'];
    }

    private function files(): FileManager
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'deploy_strategy' => 'php', 'UID' => 1001, 'GID' => 1001]);

        return new FileManager(new Project($this->system(), $model), $this->homeDir . '/.unzip-stage');
    }

    private function system(): System
    {
        $commands = &$this->commands;
        $fileSizeBlocks = &$this->fileSizeBlocks;

        return new class ($this->homeDir, $commands, $fileSizeBlocks) extends System {
            /** @param list<list<string>> $commands */
            public function __construct(private string $homeRoot, private array &$commands, private ?int &$fileSizeBlocks)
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

            // Every root write the engine has goes through one of these.
            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                throw new \RuntimeException('root command: ' . (is_array($cmd) ? implode(' ', $cmd) : $cmd));
            }

            public function filesystem(): Filesystem
            {
                return new class ($this) extends Filesystem {
                    public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        throw new \RuntimeException('root write: ' . $path);
                    }

                    public function makeDirWithParents(string $target, ?string $chown = null): void
                    {
                        throw new \RuntimeException('root mkdir: ' . $target);
                    }
                };
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = (array) $cmd;
                $this->commands[] = $argv;
                if (LocalRoot::isRequest($argv) && ! FileManagerWritesAsAccountTest::asTheAccount($argv)) {
                    throw new \RuntimeException('root process: ' . implode(' ', $argv));
                }
                if (FileManagerWritesAsAccountTest::$quotaFull && LocalRoot::action($argv) === 'account.writeCopy') {
                    $process = new Process(['sh', '-c', 'printf "cat: %s: Disk quota exceeded\n" "$1" >&2; exit 1', 'sh', LocalRoot::values($argv)[2]]);
                    $process->run();

                    return $process;
                }
                $plain = LocalRoot::plain($argv);
                if ($this->fileSizeBlocks !== null) {
                    $plain = ['sh', '-c', 'ulimit -f "$0" && exec "$@"', (string) $this->fileSizeBlocks, ...$plain];
                }
                $process = new Process($plain);
                $process->run();

                return $process;
            }
        };
    }
}
