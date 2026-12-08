<?php

namespace Tests\Integration\System\Project;

use App\System;
use App\System\Project\HomeMerge;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A restore that keeps existing files runs while the account's PHP and cron
 * can still rewrite its home, so root only renames entries at the root-owned
 * top level and the account itself extracts and merges everything below it.
 */
class HomeMergeTest extends TestCase
{
    /** The broker's account.mergeTree script (rootbroker/actions/scripts.py, COPY_THROUGH_TAR). */
    private const MERGE_SCRIPT = <<<'SH'
set -o pipefail
cd -P -- "$1" || exit 1
names=()
for name in "${@:3}"; do names+=("./$name"); done
find -P "${names[@]}" -type d -exec bash -c 't=$0/${1#./}; [ -d "$t" ] && [ ! -L "$t" ] && [ ! -O "$t" ] || exit 1; printf "skipped, owned by another user: %s\n" "${1#./}" >&2' "$2" {} \; -prune -o -print0 \
    | tar --null --no-recursion -T - -cf - \
    | tar -C "$2" -xpf - --no-same-owner --no-overwrite-dir
SH;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir() . '/pa-home-merge-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/alice', 0755, true);
        mkdir($this->base . '/outside', 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
        parent::tearDown();
    }

    public function test_root_renames_top_level_entries_and_the_account_does_the_rest(): void
    {
        $recorded = [];
        $system = $this->recordingSystem($recorded, "public_html\n.bashrc\n.restore-9\n", [
            '/home/alice/.restore-9/public_html',
            '/home/alice/public_html',
        ]);

        (new HomeMerge($system, '/home/alice', '1002', '1003', 60))
            ->merge('/var/tmp/panelalpha-backup/alice/9/home.tar.gz', '/home/alice/.restore-9');

        $asAccount = '[1002:1003]';
        $realDirectory = $asAccount.' sh -c [ -d "$1" ] && [ ! -L "$1" ] sh ';
        $this->assertSame([
            '[root] mkdir -- /home/alice/.restore-9',
            '[root] chown -- 1002:1003 /home/alice/.restore-9',
            'bash -c exec "${@:2}" < "$1" bash /var/tmp/panelalpha-backup/alice/9/home.tar.gz '
                . $asAccount . ' tar -xzpf - --no-same-owner -C /home/alice/.restore-9',
            $asAccount.' ls -1A -- /home/alice/.restore-9',
            $realDirectory . '/home/alice/.restore-9/public_html',
            $realDirectory . '/home/alice/public_html',
            $realDirectory . '/home/alice/.restore-9/.bashrc',
            $realDirectory . '/home/alice/.bashrc',
            '[root] rm -f -- /home/alice/.bashrc',
            '[root] mv -T -- /home/alice/.restore-9/.bashrc /home/alice/.bashrc',
            $asAccount . ' bash -c ' . self::MERGE_SCRIPT . ' bash /home/alice/.restore-9 /home/alice public_html',
        ], array_map(self::described(...), $recorded));
    }

    public function test_a_directory_the_account_does_not_own_is_left_out_of_the_merge(): void
    {
        $home = $this->base . '/alice';
        mkdir($home . '/public_html');
        mkdir($home . '/.wp-cli');
        // The account's own directory; .wp-cli stays this process's, as root makes it on the first WP-CLI run.
        if (!@chown($home . '/public_html', 1002) || fileowner($home . '/.wp-cli') === 1002) {
            $this->markTestSkipped('Needs to run as root to hand a directory to another user.');
        }
        $recorded = [];
        $system = $this->recordingSystem($recorded, "public_html\n.wp-cli\n", [
            $home . '/.restore-9/public_html', $home . '/public_html',
            $home . '/.restore-9/.wp-cli', $home . '/.wp-cli',
        ]);

        (new HomeMerge($system, $home, '1002', '1003', 60))->merge('/var/tmp/home.tar.gz', $home . '/.restore-9');

        $commands = array_map(self::described(...), $recorded);
        $merge = array_values(array_filter($commands, static fn (string $line): bool => str_contains($line, '--no-overwrite-dir')));
        $this->assertCount(1, $merge);
        $this->assertStringEndsWith(' public_html', $merge[0], 'only the account\'s own directory is merged');
        $this->assertSame(
            [],
            array_filter($commands, static fn (string $line): bool => str_contains($line, '.wp-cli') && !str_contains($line, '[ -d')),
            'the other one is neither merged, removed nor replaced',
        );
    }

    public function test_what_the_merge_leaves_as_it_was_is_logged_and_returned(): void
    {
        Log::spy();
        $home = $this->base . '/alice';
        mkdir($home . '/site');
        mkdir($home . '/.wp-cli');
        if (!@chown($home . '/site', 1002) || fileowner($home . '/.wp-cli') === 1002) {
            $this->markTestSkipped('Needs to run as root to hand a directory to another user.');
        }
        $recorded = [];
        $system = $this->recordingSystem($recorded, "site\n.wp-cli\n", [
            $home . '/.restore-9/site', $home . '/site',
            $home . '/.restore-9/.wp-cli', $home . '/.wp-cli',
        ], "skipped, owned by another user: site/.lscache\n");

        $skipped = (new HomeMerge($system, $home, '1002', '1003', 60))->merge('/var/tmp/home.tar.gz', $home . '/.restore-9');

        $this->assertSame([$home . '/.wp-cli', $home . '/site/.lscache'], $skipped);
        foreach ($skipped as $path) {
            Log::shouldHaveReceived('warning')
                ->with("Restore left {$path} as it was: the account does not own it, so its files were not restored.");
        }
    }

    public function test_archive_files_overwrite_and_every_other_file_stays(): void
    {
        $this->requiresGnuTar();
        $home = $this->home();
        $this->write($home . '/public_html/index.php', 'old index');
        $this->write($home . '/public_html/keep.php', 'kept');
        $this->write($home . '/.bashrc', 'old rc');
        $this->write($home . '/data/sub/old.txt', 'old data');
        $archive = $this->archive([
            'public_html/index.php' => 'new index',
            'public_html/added/a.txt' => 'added',
            '.bashrc' => 'new rc',
            'data/sub/new.txt' => 'new data',
            'fresh/f.txt' => 'fresh',
        ]);

        $this->merge($archive);

        $this->assertSame('new index', file_get_contents($home . '/public_html/index.php'));
        $this->assertSame('kept', file_get_contents($home . '/public_html/keep.php'));
        $this->assertSame('added', file_get_contents($home . '/public_html/added/a.txt'));
        $this->assertSame('new rc', file_get_contents($home . '/.bashrc'));
        $this->assertSame('old data', file_get_contents($home . '/data/sub/old.txt'));
        $this->assertSame('new data', file_get_contents($home . '/data/sub/new.txt'));
        $this->assertSame('fresh', file_get_contents($home . '/fresh/f.txt'));
    }

    public function test_a_symlink_at_the_top_level_is_replaced_not_followed(): void
    {
        $this->requiresGnuTar();
        $home = $this->home();
        symlink($this->base . '/outside', $home . '/x');
        $archive = $this->archive(['x/evil' => 'payload']);

        $this->merge($archive);

        $this->assertSame([], $this->entries($this->base . '/outside'), 'the symlink target received nothing');
        $this->assertFalse(is_link($home . '/x'));
        $this->assertSame('payload', file_get_contents($home . '/x/evil'));
    }

    public function test_a_symlink_below_the_top_level_is_replaced_not_followed(): void
    {
        $this->requiresGnuTar();
        $home = $this->home();
        $this->write($home . '/public_html/keep.php', 'kept');
        symlink($this->base . '/outside', $home . '/public_html/x');
        $archive = $this->archive(['public_html/x/evil' => 'payload']);

        $this->merge($archive);

        $this->assertSame([], $this->entries($this->base . '/outside'), 'the symlink target received nothing');
        $this->assertFalse(is_link($home . '/public_html/x'));
        $this->assertSame('payload', file_get_contents($home . '/public_html/x/evil'));
        $this->assertSame('kept', file_get_contents($home . '/public_html/keep.php'));
    }

    public function test_a_directory_is_never_replaced_by_a_file_and_stays_whole(): void
    {
        $this->requiresGnuTar();
        $home = $this->home();
        $this->write($home . '/public_html/index.php', 'live');
        $archive = $this->archive(['public_html' => 'now a file']);

        try {
            $this->merge($archive);
            $this->fail('A file must not replace a live directory');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("Failed to move restored 'public_html' into the home", $e->getMessage());
        }

        $this->assertSame('live', file_get_contents($home . '/public_html/index.php'));
    }

    private function merge(string $archive): void
    {
        (new HomeMerge($this->executingSystem(), $this->home(), (string) getmyuid(), (string) getmygid(), 60))
            ->merge($archive, $this->home() . '/.restore-9');
    }

    private function home(): string
    {
        return $this->base . '/alice';
    }

    private function write(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $contents);
    }

    /**
     * @param array<string, string> $files
     */
    private function archive(array $files): string
    {
        $src = $this->base . '/src-' . bin2hex(random_bytes(4));
        mkdir($src, 0755, true);
        foreach ($files as $relative => $contents) {
            $this->write($src . '/' . $relative, $contents);
        }

        $archive = $this->base . '/archive-' . bin2hex(random_bytes(4)) . '.tar.gz';
        (new Process(['tar', '-C', $src, '-czf', $archive, '.']))->mustRun();

        return $archive;
    }

    /**
     * @return list<string>
     */
    private function entries(string $dir): array
    {
        $entries = scandir($dir);

        return $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
    }

    private function requiresGnuTar(): void
    {
        $tar = new Process(['tar', '--version']);
        $tar->run();
        $bash = new Process(['bash', '-c', 'true']);
        $bash->run();
        if (!str_contains($tar->getOutput(), 'GNU tar') || !$bash->isSuccessful()) {
            $this->markTestSkipped('The merge relies on GNU tar and bash, as the engine container has them.');
        }
    }

    /**
     * @param list<list<string>> $recorded
     * @param list<string> $directories
     */
    private function recordingSystem(array &$recorded, string $listing, array $directories, string $mergeStderr = ''): System
    {
        return new class ($recorded, $listing, $directories, $mergeStderr) extends System {
            /** @var list<list<string>> */
            private array $recorded;

            /**
             * @param list<list<string>> $recorded
             * @param list<string> $directories
             */
            public function __construct(array &$recorded, private string $listing, private array $directories, private string $mergeStderr)
            {
                $this->recorded = &$recorded;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->recorded[] = is_array($cmd) ? array_values($cmd) : [$cmd];
                $argv = is_array($cmd) ? LocalRoot::plain($cmd) : [$cmd];
                $isDirectoryCheck = in_array('sh', $argv, true) && str_contains(implode(' ', $argv), '[ ! -L "$1" ]');
                $succeeds = !$isDirectoryCheck || in_array(end($argv), $this->directories, true);
                $output = in_array('ls', $argv, true) ? $this->listing : '';

                $stderr = in_array('account.mergeTree', $cmd, true) ? $this->mergeStderr : '';
                $process = new Process(['sh', '-c', 'printf %s "$1"; printf %s "$3" >&2; exit "$2"', 'sh', $output, $succeeds ? '0' : '1', $stderr]);
                $process->run();

                return $process;
            }
        };
    }

    /**
     * `[root]` or `[UID:GID]`, then the command the broker runs.
     *
     * @param list<string> $argv
     */
    private static function described(array $argv): string
    {
        $at = array_search(LocalRoot::CLIENT, $argv, true);
        if ($at === false) {
            return implode(' ', $argv);
        }
        $request = array_slice($argv, $at);
        $asAccount = str_starts_with((string) LocalRoot::action($request), 'account.');
        $who = $asAccount ? implode(':', array_slice(LocalRoot::values($request), 0, 2)) : 'root';

        return implode(' ', [...array_slice($argv, 0, $at), "[{$who}]", ...LocalRoot::plain($request)]);
    }

    /** Runs the merge as this test process, through pa-root-local. */
    private function executingSystem(): System
    {
        return new class () extends System {
            public function __construct()
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process($this->throughLocalRoot(is_array($cmd) ? array_values($cmd) : [$cmd]));
                $process->setTimeout($timeout);
                $process->run();

                return $process;
            }

            /**
             * @param list<string> $argv
             * @return list<string>
             */
            private function throughLocalRoot(array $argv): array
            {
                return array_map(static fn (string $word): string => $word === LocalRoot::CLIENT ? LocalRoot::client() : $word, $argv);
            }
        };
    }
}
