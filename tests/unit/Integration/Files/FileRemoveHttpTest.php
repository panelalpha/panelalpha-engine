<?php

namespace Tests\Integration\Files;

use App\Http\Middleware\Authenticate;
use App\Mcp\Tools\Api\Files\FileDeleteTool;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Symfony\Component\Process\Process;
use Tests\Support\BrokerScripts;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * file_delete says "file or directory", but a directory only goes with
 * `recursive`, which the tool did not expose; rm's "Is a directory" came back
 * as a 400. What is there is asked as the account, not by the controller.
 */
class FileRemoveHttpTest extends TestCase
{
    private string $tmpRoot;

    /** @var System&object{processJournal: list<array<int, string>>} */
    private System $system;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/pa-file-remove-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/home/alice/dir/sub', 0777, true);
        file_put_contents($this->tmpRoot . '/home/alice/file.txt', 'x');

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        (require base_path('database/migrations/2014_10_12_000000_create_users_table.php'))->up();

        $user = new User();
        $user->username = 'alice';
        $user->domain = 'alice.test';
        $user->password = 'secret';
        $user->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $user->save();

        $this->system = $this->fakeSystem($this->tmpRoot);
        $this->app->instance(System::class, $this->system);
        $this->withoutMiddleware(Authenticate::class);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');
        exec('rm -rf ' . escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_a_directory_without_recursive_is_a_clear_422_and_rm_never_runs(): void
    {
        $response = $this->deleteJson('/api/projects/alice/files/remove?path=dir');

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('recursive');
        $this->assertSame(['confine', 'entry-type'], $this->ran());
    }

    public function test_a_directory_with_recursive_is_removed_with_rm_r(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=dir&recursive=1')->assertOk();

        $this->assertSame(['rm', '-f', '-r', $this->tmpRoot . '/home/alice/dir'], $this->rmCall());
    }

    /** A query string carries a boolean as text: `recursive=false` is read as false, not as a non-empty string. */
    public function test_recursive_false_keeps_a_directory_as_leaving_it_out_does(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=dir&recursive=false')
            ->assertStatus(422)
            ->assertJsonValidationErrors('recursive');

        $this->assertSame(['confine', 'entry-type'], $this->ran());
    }

    public function test_recursive_true_removes_a_directory_with_rm_r(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=dir&recursive=true')->assertOk();

        $this->assertSame(['rm', '-f', '-r', $this->tmpRoot . '/home/alice/dir'], $this->rmCall());
    }

    public function test_a_file_needs_no_recursive(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=file.txt')->assertOk();

        $this->assertSame(['rm', '-f', $this->tmpRoot . '/home/alice/file.txt'], $this->rmCall());
    }

    public function test_a_link_whose_target_is_missing_is_removed(): void
    {
        symlink($this->tmpRoot . '/gone', $this->tmpRoot . '/home/alice/dangling');

        $this->deleteJson('/api/projects/alice/files/remove?path=dangling')->assertOk();

        $this->assertSame(['rm', '-f', $this->tmpRoot . '/home/alice/dangling'], $this->rmCall());
    }

    public function test_a_link_to_a_directory_outside_removes_the_link_without_recursive(): void
    {
        mkdir($this->tmpRoot . '/outside');
        symlink($this->tmpRoot . '/outside', $this->tmpRoot . '/home/alice/out');

        $this->deleteJson('/api/projects/alice/files/remove?path=out')->assertOk();

        $this->assertSame(['rm', '-f', $this->tmpRoot . '/home/alice/out'], $this->rmCall());
    }

    /** rm given `SL/` follows the link and empties the folder it points to; only the link goes. */
    public function test_a_link_to_a_directory_named_with_a_trailing_slash_removes_only_the_link(): void
    {
        file_put_contents($this->tmpRoot . '/home/alice/dir/keep.txt', 'x');
        symlink($this->tmpRoot . '/home/alice/dir', $this->tmpRoot . '/home/alice/SL');

        $this->deleteJson('/api/projects/alice/files/remove?path=SL/&recursive=1')->assertOk();

        $this->assertSame(['rm', '-f', '-r', $this->tmpRoot . '/home/alice/SL'], $this->rmCall());
    }

    /** `x ` next to `x`: trimmed, the path removed `x`, the file nobody asked for, and said so. */
    public function test_a_name_ending_in_a_space_removes_that_file_and_not_its_trimmed_twin(): void
    {
        file_put_contents($this->tmpRoot . '/home/alice/x', 'keep');
        file_put_contents($this->tmpRoot . '/home/alice/x ', 'space');

        $this->deleteJson('/api/projects/alice/files/remove?path=' . rawurlencode('x '))->assertOk();

        $this->assertSame(['rm', '-f', $this->tmpRoot . '/home/alice/x '], $this->rmCall());
    }

    public function test_a_missing_path_is_still_a_404_and_rm_never_runs(): void
    {
        $this->deleteJson('/api/projects/alice/files/remove?path=nothing-here')
            ->assertNotFound()
            ->assertJson(['message' => 'Invalid path']);

        $this->assertSame(['confine', 'entry-type'], $this->ran());
    }

    /** The engine's PHP cannot see into a directory only the account can enter; rm as the account can. */
    public function test_a_file_only_the_account_can_see_is_removed(): void
    {
        $path = $this->tmpRoot . '/home/alice/private/secret.txt';
        $this->system->accountSees[$path] = 'file';

        $this->assertFileDoesNotExist($path);
        $this->deleteJson('/api/projects/alice/files/remove?path=private/secret.txt')->assertOk();

        $this->assertSame(['rm', '-f', $path], $this->rmCall());
    }

    public function test_a_directory_only_the_account_can_see_still_needs_recursive(): void
    {
        $this->system->accountSees[$this->tmpRoot . '/home/alice/private/dir'] = 'dir';

        $this->deleteJson('/api/projects/alice/files/remove?path=private/dir')
            ->assertStatus(422)
            ->assertJsonValidationErrors('recursive');
    }

    /** The home itself is root's: the account cannot unlink what sits directly in it, so rm never starts on it. */
    public function test_a_directory_the_account_may_not_unlink_is_refused_before_anything_in_it_is_removed(): void
    {
        $this->system->unlinkDenied = true;

        $this->deleteJson('/api/projects/alice/files/remove?path=dir&recursive=true')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'not_writable')
            ->assertJsonPath('problems.0.folder', '/')
            ->assertJsonPath('message', "/dir cannot be removed: / is not a folder the project's account can write to.");

        $this->assertSame(['confine', 'entry-type', 'rm'], $this->ran());
        $this->assertDirectoryExists($this->tmpRoot . '/home/alice/dir/sub');
    }

    /** rm still names an entry deeper down that it could not unlink. */
    public function test_an_entry_deeper_down_the_account_may_not_unlink_is_the_not_writable_422_mkdir_gives(): void
    {
        $this->system->rmDenied = true;

        $this->deleteJson('/api/projects/alice/files/remove?path=dir&recursive=1')
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'not_writable')
            ->assertJsonPath('message', "/dir cannot be removed: / is not a folder the project's account can write to.");
    }

    public function test_the_tool_forwards_recursive(): void
    {
        $response = (new FileDeleteTool())->handle(new Request([
            'name' => 'alice',
            'path' => 'dir',
            'recursive' => true,
            'confirm' => true,
        ]));

        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame(['rm', '-f', '-r', $this->tmpRoot . '/home/alice/dir'], $this->rmCall());
    }

    /**
     * The rm the broker runs as the account, after the confinement check and the question what is there. The script
     * takes the path and the recursive flag first, then shifts them off and passes the rest to rm.
     *
     * @return list<string>
     */
    private function rmCall(): array
    {
        $this->assertSame(['confine', 'entry-type', 'rm'], $this->ran());
        $request = $this->system->processJournal[2];
        $this->assertSame('account.removeEntry', LocalRoot::action($request));
        $plain = LocalRoot::plain($request);
        $this->assertSame(BrokerScripts::removeEntry(), $plain[2]);

        return ['rm', ...array_slice($plain, 6)];
    }

    /** @return list<string> */
    private function ran(): array
    {
        return array_map(fn (array $request): string => match (true) {
            in_array(BrokerScripts::confine(), LocalRoot::plain($request), true) => 'confine',
            in_array(BrokerScripts::entryType(), LocalRoot::plain($request), true) => 'entry-type',
            in_array(BrokerScripts::removeEntry(), LocalRoot::plain($request), true) => 'rm',
            default => (string) LocalRoot::plain($request)[0],
        }, $this->system->processJournal);
    }

    private function fakeSystem(string $root): System
    {
        return new class ($root) extends System {
            /** @var list<array<int, string>> */
            public array $processJournal = [];

            /** @var array<string, string> path => what the account sees there, where the engine sees nothing */
            public array $accountSees = [];

            /** rm answers as it does for an entry in a folder the account cannot write to */
            public bool $rmDenied = false;

            /** the remove script answers as it does for an entry directly in a folder the account cannot write to */
            public bool $unlinkDenied = false;

            public function __construct(private string $root)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root . '/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            /** Runs what the broker would, as this process; the remove script is only recorded. */
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->processJournal[] = is_array($cmd) ? $cmd : [$cmd];
                $argv = LocalRoot::plain((array) $cmd);
                $seen = $this->accountSees[rtrim((string) end($argv), '/')] ?? null;
                if ($seen !== null && in_array(BrokerScripts::entryType(), $argv, true)) {
                    $argv = ['echo', $seen];
                } elseif (in_array(BrokerScripts::removeEntry(), $argv, true)) {
                    $argv = $this->removeAnswer((string) end($argv));
                }
                $process = new Process($argv);
                $process->run();

                return $process;
            }

            /** @return list<string> */
            private function removeAnswer(string $path): array
            {
                return match (true) {
                    $this->unlinkDenied => ['sh', '-c', 'printf %s "$0"; exit 6', dirname(rtrim($path, '/'))],
                    $this->rmDenied => ['sh', '-c', 'echo "rm: cannot remove \'$0\': Permission denied" >&2; exit 1', $path],
                    default => ['true'],
                };
            }
        };
    }
}
