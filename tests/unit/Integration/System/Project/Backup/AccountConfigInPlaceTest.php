<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\User;
use App\Support\JobDeadline;
use App\System;
use App\System\Project;
use App\System\Project\Backup\AccountConfig;
use App\System\Project\Backup\ProjectFiles;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\HostCommand;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A container's ~/.panelalpha put back into the account it was backed up from: what an archive leaves out stays where
 * it is, and a restore that fails later gets the directory it replaced back whole.
 */
class AccountConfigInPlaceTest extends TestCase
{
    use InMemoryDatabase;

    private const string LIVE = '/home/alice/.panelalpha';

    private const string ASIDE = '/home/alice/.panelalpha.pre-restore';

    /** @var list<list<string>> */
    public array $ran = [];

    private const string INCOMING = '/home/alice/.panelalpha.incoming';

    /** @var array<string, list<string>> directory => the entries it lists; a directory not named here does not exist */
    public array $entries = [];

    /** @var list<string> what the archive unpacks to */
    public array $archived = ['readeck', 'app-credentials.env'];

    public ?string $failOn = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    public function test_the_directory_is_replaced_and_what_an_archive_leaves_out_is_carried_over(): void
    {
        $this->entries = [
            self::LIVE => ['readeck', 'archives', 'cron', 'cloudflared.env', 'archive-extract-1f', 'app-credentials.env'],
        ];

        $this->config()->restoreInPlace('/staging/panelalpha.tar.gz', $this->files());

        $this->assertSame([
            ['rm', '-rf', '--', self::ASIDE],
            'extract:/staging/panelalpha.tar.gz:.panelalpha.incoming',
            ['mv', '--', self::LIVE, self::ASIDE],
            ['mv', '--', self::INCOMING, self::LIVE],
            ['chmod', '--', '700', self::LIVE],
            ['mv', '--', self::ASIDE.'/archives', self::LIVE.'/archives'],
            ['mv', '--', self::ASIDE.'/cron', self::LIVE.'/cron'],
            ['mv', '--', self::ASIDE.'/cloudflared.env', self::LIVE.'/cloudflared.env'],
            ['mv', '--', self::ASIDE.'/archive-extract-1f', self::LIVE.'/archive-extract-1f'],
        ], $this->ran);
        $this->assertSame(['readeck', 'app-credentials.env', 'archives', 'cron', 'cloudflared.env', 'archive-extract-1f'], $this->entries[self::LIVE]);
        $this->assertSame(['readeck', 'app-credentials.env'], $this->entries[self::ASIDE], 'the directory replaced stays aside, without what the backup never held');
    }

    public function test_a_restore_then_a_roll_back_leaves_the_directory_as_it_was(): void
    {
        $before = ['readeck', 'archives', 'cron', 'written-after-the-backup'];
        $this->entries = [self::LIVE => $before];
        $this->archived = ['readeck', 'only-in-the-backup'];
        $config = $this->config();

        $config->restoreInPlace('/staging/panelalpha.tar.gz', $this->files());
        $config->rollBack();

        $after = $this->entries[self::LIVE];
        sort($after);
        sort($before);
        $this->assertSame($before, $after);
        $this->assertArrayNotHasKey(self::ASIDE, $this->entries);
        $this->assertArrayNotHasKey(self::INCOMING, $this->entries);
    }

    public function test_a_roll_back_takes_what_was_carried_over_back_with_the_directory(): void
    {
        $this->entries = [
            self::LIVE => ['readeck', 'cron', 'cloudflared.env'],
            self::ASIDE => ['readeck', 'app-credentials.env'],
        ];

        $this->config()->rollBack();

        $this->assertSame([
            ['mv', '--', self::LIVE.'/cron', self::ASIDE.'/cron'],
            ['mv', '--', self::LIVE.'/cloudflared.env', self::ASIDE.'/cloudflared.env'],
            ['rm', '-rf', '--', self::LIVE],
            ['mv', '--', self::ASIDE, self::LIVE],
        ], $this->ran);
    }

    /** A fill's roll back finds the account's own entries still aside: nothing of the failed fill is moved onto them. */
    public function test_a_roll_back_never_moves_an_entry_onto_one_the_directory_set_aside_still_holds(): void
    {
        $this->entries = [
            self::LIVE => ['cron', 'wordpress'],
            self::ASIDE => ['cron', 'archives'],
        ];

        $this->config()->rollBack();

        $this->assertSame([
            ['rm', '-rf', '--', self::LIVE],
            ['mv', '--', self::ASIDE, self::LIVE],
        ], $this->ran);
    }

    public function test_a_roll_back_without_a_directory_set_aside_changes_nothing(): void
    {
        $this->entries = [self::LIVE => ['cron', 'readeck']];

        $this->config()->rollBack();

        $this->assertSame([], $this->ran);
    }

    public function test_an_account_without_the_directory_gets_the_backups_and_an_empty_one_aside(): void
    {
        $this->config()->restoreInPlace('/staging/panelalpha.tar.gz', $this->files());

        $this->assertSame([
            ['rm', '-rf', '--', self::ASIDE],
            'extract:/staging/panelalpha.tar.gz:.panelalpha.incoming',
            ['mkdir', '-m', '700', '--', self::ASIDE],
            ['mv', '--', self::INCOMING, self::LIVE],
            ['chmod', '--', '700', self::LIVE],
        ], $this->ran);
    }

    public function test_a_directory_that_cannot_be_moved_in_leaves_no_unpacked_copy_and_is_put_back(): void
    {
        $this->entries = [self::LIVE => ['readeck']];
        $this->failOn = self::INCOMING;

        try {
            $this->config()->restoreInPlace('/staging/panelalpha.tar.gz', $this->files());
            $this->fail('the failed move must fail the restore');
        } catch (\RuntimeException $e) {
            $this->assertSame('mv failed', $e->getMessage());
        }

        $this->assertSame(['rm', '-rf', '--', self::INCOMING], $this->ran[array_key_last($this->ran)]);
        $this->assertArrayNotHasKey(self::LIVE, $this->entries);

        $this->config()->rollBack();

        $this->assertSame(['readeck'], $this->entries[self::LIVE]);
        $this->assertArrayNotHasKey(self::ASIDE, $this->entries);
    }

    /** @param list<string> $argv a move, a removal or a mkdir, applied to {@see $entries} */
    public function apply(array $argv): void
    {
        $paths = array_slice($argv, (int) array_search('--', $argv, true) + 1);
        if ($argv[0] === 'rm') {
            unset($this->entries[$paths[0]]);
        } elseif ($argv[0] === 'mkdir') {
            $this->entries[$paths[0]] = [];
        } elseif ($argv[0] === 'mv' && array_key_exists($paths[0], $this->entries)) {
            $this->entries[$paths[1]] = $this->entries[$paths[0]];
            unset($this->entries[$paths[0]]);
        } elseif ($argv[0] === 'mv') {
            $this->entries[dirname($paths[0])] = array_values(array_diff($this->entries[dirname($paths[0])], [basename($paths[0])]));
            $this->entries[dirname($paths[1])][] = basename($paths[1]);
        }
    }

    private function config(): AccountConfig
    {
        return new AccountConfig($this->project(), JobDeadline::startingNow());
    }

    private function files(): ProjectFiles
    {
        return new class($this->project(), JobDeadline::startingNow(), $this) extends ProjectFiles
        {
            public function __construct(Project $project, JobDeadline $deadline, private readonly AccountConfigInPlaceTest $test)
            {
                parent::__construct($project, $deadline);
            }

            public function extract(string $archivePath, string $incomingDir): void
            {
                $this->test->ran[] = "extract:{$archivePath}:{$incomingDir}";
                $this->test->entries[$this->path($incomingDir)] = $this->test->archived;
            }
        };
    }

    private function project(): Project
    {
        $user = User::findByUsername('alice')
            ?? $this->makeUser('alice', ['template' => 'dind', 'mysql_prefix' => 'alice_', 'UID' => 1301, 'GID' => 1302]);

        return new Project($this->system(), $user);
    }

    private function system(): System
    {
        return new class($this) extends System
        {
            public function __construct(private readonly AccountConfigInPlaceTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $argv = (array) HostCommand::argv($cmd);
                if ($this->test->failOn !== null && ($argv[0] ?? null) === 'mv' && in_array($this->test->failOn, $argv, true)) {
                    throw new \RuntimeException('mv failed');
                }
                $this->test->ran[] = $argv;
                $this->test->apply($argv);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? array_values($cmd) : [];
                $path = (string) (LocalRoot::values($argv)[0] ?? '');
                if (LocalRoot::action($argv) === 'files.removeTree') {
                    $this->test->ran[] = ['rm', '-rf', '--', $path];
                    $this->test->apply(['rm', '-rf', '--', $path]);

                    return FakeProcess::ok();
                }
                if (! array_key_exists($path, $this->test->entries)) {
                    return FakeProcess::failed('', 1);
                }

                return FakeProcess::ok(LocalRoot::action($argv) === 'files.listAllNames' ? implode("\n", $this->test->entries[$path])."\n" : '');
            }
        };
    }
}
