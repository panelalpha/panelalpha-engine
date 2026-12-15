<?php

namespace Tests\Integration\Files;

use App\Http\Middleware\Authenticate;
use App\System;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * What files/mkdir, files/put-contents and files/mv answer when the request cannot be done, run through the broker's
 * own scripts as this process: a missing folder is named rather than the root-owned home above it, an empty file can be
 * written, and mv refuses what cp already refuses with a field instead of its shell line.
 */
class FileErrorAnswersHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root writes to a 0555 directory.');
        }

        $this->tmpRoot = sys_get_temp_dir().'/pa-file-errors-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/home/alice/site', 0777, true);
        file_put_contents($this->tmpRoot.'/home/alice/site/a.txt', 'A');
        chmod($this->tmpRoot.'/home/alice', 0555);

        $this->bootInMemoryDatabase();
        $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $this->app->instance(System::class, $this->fakeSystem($this->tmpRoot));
        $this->withoutMiddleware(Authenticate::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->tmpRoot)) {
            chmod($this->tmpRoot.'/home/alice', 0755);
            exec('rm -rf '.escapeshellarg($this->tmpRoot));
        }
        parent::tearDown();
    }

    public function test_a_mkdir_below_a_missing_folder_names_the_folder_that_is_missing(): void
    {
        $this->postJson('/api/projects/alice/files/mkdir', ['path' => '/nosuchdir/x/y'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'path')
            ->assertJsonPath('problems.0.code', 'folder_missing')
            ->assertJsonPath('problems.0.folder', '/nosuchdir')
            ->assertJsonPath('problems.0.message', '/nosuchdir/x/y cannot be created: /nosuchdir does not exist. Create it first, or send parents: true to create the missing folders too.');

        $this->postJson('/api/projects/alice/files/mkdir', ['path' => '/site/missing/x'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'folder_missing')
            ->assertJsonPath('problems.0.folder', '/site/missing');

        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/home/alice/nosuchdir');
        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/home/alice/site/missing');
    }

    public function test_a_write_into_a_folder_that_cannot_be_created_names_the_missing_folder(): void
    {
        $this->putJson('/api/projects/alice/files/put-contents', ['path' => '/nosuchdir/x.txt', 'contents' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'folder_missing')
            ->assertJsonPath('problems.0.folder', '/nosuchdir')
            ->assertJsonPath('problems.0.message', "/nosuchdir/x.txt cannot be written: /nosuchdir does not exist. / is not a folder the project's account can create it in.");

        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/home/alice/nosuchdir');
    }

    public function test_an_empty_contents_writes_an_empty_file(): void
    {
        $this->putJson('/api/projects/alice/files/put-contents', ['path' => '/site/empty.txt', 'contents' => ''])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFileExists($this->tmpRoot.'/home/alice/site/empty.txt');
        $this->assertSame('', file_get_contents($this->tmpRoot.'/home/alice/site/empty.txt'));
    }

    public function test_contents_that_are_missing_or_not_a_string_are_still_refused(): void
    {
        $this->putJson('/api/projects/alice/files/put-contents', ['path' => '/site/b.txt'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('contents');
        $this->putJson('/api/projects/alice/files/put-contents', ['path' => '/site/b.txt', 'contents' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('contents');
        $this->putJson('/api/projects/alice/files/put-contents', ['path' => '', 'contents' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('path');

        $this->assertFileDoesNotExist($this->tmpRoot.'/home/alice/site/b.txt');
    }

    public function test_a_move_of_a_missing_source_is_a_422_on_source_path_without_the_shell_line(): void
    {
        $response = $this->putJson('/api/projects/alice/files/mv', ['source_path' => '/site/nope.txt', 'dest_path' => '/site/x.txt'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'source_path')
            ->assertJsonPath('problems.0.code', 'not_found')
            ->assertJsonPath('problems.0.message', 'No file or folder at /site/nope.txt.');

        $this->assertStringNotContainsString('exit code', (string) $response->getContent());
        $this->assertFileDoesNotExist($this->tmpRoot.'/home/alice/site/x.txt');
    }

    public function test_a_move_onto_itself_or_into_itself_is_refused_like_a_copy(): void
    {
        $this->putJson('/api/projects/alice/files/mv', ['source_path' => '/site/a.txt', 'dest_path' => '/site/a.txt'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'dest_path')
            ->assertJsonPath('problems.0.code', 'destination_inside_source')
            ->assertJsonPath('problems.0.message', 'Cannot move /site/a.txt into itself: choose a destination outside it.');
        $this->putJson('/api/projects/alice/files/mv', ['source_path' => '/site', 'dest_path' => '/site/inner'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'destination_inside_source');

        $this->assertSame('A', file_get_contents($this->tmpRoot.'/home/alice/site/a.txt'));
    }

    public function test_a_move_of_an_entry_that_is_there_still_moves_it(): void
    {
        $this->putJson('/api/projects/alice/files/mv', ['source_path' => '/site/a.txt', 'dest_path' => '/site/b.txt'])->assertOk();

        $this->assertSame('A', file_get_contents($this->tmpRoot.'/home/alice/site/b.txt'));
        $this->assertFileDoesNotExist($this->tmpRoot.'/home/alice/site/a.txt');
    }

    private function fakeSystem(string $root): System
    {
        return new class($root) extends System
        {
            public function __construct(private string $root) {}

            public function engineDirPath(): string
            {
                return $this->root.'/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            /** Runs as this process, through pa-root-local. */
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(LocalRoot::argv((array) $cmd));
                $process->run();

                return $process;
            }
        };
    }
}
