<?php

namespace Tests\Integration\System\Project;

use App\System;
use App\System\Project\HomeSwap;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class HomeSwapTest extends TestCase
{
    /** @var list<array{argv: list<string>, successful: bool, output: string}> */
    private array $recorded = [];

    public function test_a_push_swap_moves_the_home_aside_and_the_incoming_in(): void
    {
        $system = $this->recordingSystem([
            '/home/alice' => "project\ndocker\n.incoming\n.pre-push\n",
            '/home/alice/.incoming' => "project\n.htaccess\n",
        ]);

        (new HomeSwap($system, '/home/alice', 60))->swap(
            '/home/alice/.incoming',
            '/home/alice/.pre-push',
            ['docker', '.incoming', '.pre-push'],
            'push swap',
        );

        $this->assertSame([
            'mkdir -p -- /home/alice/.pre-push',
            'ls -1A -- /home/alice/.incoming',
            'ls -1A -- /home/alice',
            'mv -- /home/alice/project /home/alice/.pre-push/',
            'mv -- /home/alice/.incoming/project /home/alice/',
            'mv -- /home/alice/.incoming/.htaccess /home/alice/',
            'test -d /home/alice/.incoming',
            'rmdir -- /home/alice/.incoming',
        ], $this->commands());
    }

    /**
     * The directory of an addon domain or subdomain stays where it is when the incoming files do not bring one: a
     * restore of a backup taken before the domain existed, or a push from a staging copy that never had it.
     */
    public function test_another_domains_directory_stays_unless_the_incoming_files_bring_their_own(): void
    {
        $system = $this->recordingSystem([
            '/home/alice' => "public_html\naddon.test\nblog.test\n.incoming\n",
            '/home/alice/.incoming' => "public_html\nblog.test\n",
        ]);

        (new HomeSwap($system, '/home/alice', 60))->swap(
            '/home/alice/.incoming',
            '/home/alice/.pre-restore-7',
            ['.incoming', '.pre-restore-7'],
            'restore',
            ['addon.test', 'blog.test'],
        );

        $this->assertSame([
            'mkdir -p -- /home/alice/.pre-restore-7',
            'ls -1A -- /home/alice/.incoming',
            'ls -1A -- /home/alice',
            'mv -- /home/alice/public_html /home/alice/.pre-restore-7/',
            'mv -- /home/alice/blog.test /home/alice/.pre-restore-7/',
            'mv -- /home/alice/.incoming/public_html /home/alice/',
            'mv -- /home/alice/.incoming/blog.test /home/alice/',
            'test -d /home/alice/.incoming',
            'rmdir -- /home/alice/.incoming',
        ], $this->commands());
    }

    /**
     * A push into a classic home replaces only the site's own directory: other domains' document roots, a directory the
     * customer made (~/qa-sibling-proof) and the home's own dotfiles stay, whatever the staging copy had.
     */
    public function test_a_push_of_the_site_alone_leaves_everything_else_in_the_home(): void
    {
        $system = $this->recordingSystem([
            '/home/alice' => "shop.test
addon.test
qa-sibling-proof
.ssh
notes.txt
docker
.incoming
.pre-push
",
            '/home/alice/.incoming' => "shop.test
",
        ]);
        $swap = new HomeSwap($system, '/home/alice', 60);

        $swap->swap(
            '/home/alice/.incoming',
            '/home/alice/.pre-push',
            ['docker', '.incoming', '.pre-push'],
            'push swap',
            ['addon.test'],
            ['shop.test'],
        );

        $moves = array_values(array_filter($this->commands(), static fn (string $c): bool => str_starts_with($c, 'mv ')));
        $this->assertSame([
            'mv -- /home/alice/shop.test /home/alice/.pre-push/',
            'mv -- /home/alice/.incoming/shop.test /home/alice/',
        ], $moves);
        $this->assertSame(['addon.test', 'qa-sibling-proof', '.ssh', 'notes.txt'], $swap->keptEntries());
    }

    public function test_a_site_push_with_anything_else_incoming_is_refused_before_a_move(): void
    {
        $system = $this->recordingSystem([
            '/home/alice' => "shop.test
qa-sibling-proof
",
            '/home/alice/.incoming' => "shop.test
qa-sibling-proof
",
        ]);

        try {
            (new HomeSwap($system, '/home/alice', 60))->swap(
                '/home/alice/.incoming', '/home/alice/.pre-push', ['.incoming', '.pre-push'], 'push swap', [], ['shop.test'],
            );
            $this->fail('the swap went ahead');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('qa-sibling-proof', $e->getMessage());
        }
        $this->assertSame([], array_values(array_filter($this->commands(), static fn (string $c): bool => str_starts_with($c, 'mv '))));
    }

    public function test_a_failed_move_keeps_the_push_context_wording(): void
    {
        $system = $this->recordingSystem(
            ['/home/alice' => "project\n"],
            failingCommand: 'mv',
            failureMessage: 'Permission denied',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Failed to move 'project' aside before push swap: Permission denied");

        (new HomeSwap($system, '/home/alice', 60))->swap(
            '/home/alice/.incoming',
            '/home/alice/.pre-push',
            ['docker', '.incoming', '.pre-push'],
            'push swap',
        );
    }

    public function test_undo_moves_back_only_what_a_half_finished_swap_moved(): void
    {
        $system = $this->recordingSystem(
            [
                '/home/alice' => "project\npublic_html\n",
                '/home/alice/.incoming' => "project\n",
            ],
            failingCommand: 'mv',
            failureMessage: 'No space left',
            failAfter: 1,
        );
        $swap = new HomeSwap($system, '/home/alice', 60);
        try {
            $swap->swap('/home/alice/.incoming', '/home/alice/.pre-push', ['.incoming', '.pre-push'], 'push swap');
        } catch (\RuntimeException) {
        }
        $this->recorded = [];

        $swap->undo('/home/alice/.incoming', '/home/alice/.pre-push', 'push');

        $this->assertTrue($swap->hasStarted());
        $this->assertSame(['mv -- /home/alice/.pre-push/project /home/alice/'], $this->commands());
    }

    public function test_undo_after_a_whole_swap_moves_the_incoming_out_and_the_aside_back(): void
    {
        $system = $this->recordingSystem([
            '/home/alice' => "project\n",
            '/home/alice/.incoming' => "project\n.htaccess\n",
        ]);
        $swap = new HomeSwap($system, '/home/alice', 60);
        $swap->swap('/home/alice/.incoming', '/home/alice/.pre-push', ['.incoming', '.pre-push'], 'push swap');
        $this->recorded = [];

        $swap->undo('/home/alice/.incoming', '/home/alice/.pre-push', 'push');

        $this->assertSame([
            'mkdir -p -- /home/alice/.incoming',
            'mv -- /home/alice/project /home/alice/.incoming/',
            'mv -- /home/alice/.htaccess /home/alice/.incoming/',
            'mv -- /home/alice/.pre-push/project /home/alice/',
        ], $this->commands());
    }

    /**
     * @return list<string>
     */
    private function commands(): array
    {
        return array_map(
            function (array $record): string {
                $this->assertTrue(LocalRoot::isRequest($record['argv']), implode(' ', $record['argv']));

                return implode(' ', LocalRoot::plain($record['argv']));
            },
            $this->recorded,
        );
    }

    /**
     * @param array<string, string> $listOutputs
     */
    private function recordingSystem(
        array $listOutputs,
        ?string $failingCommand = null,
        string $failureMessage = '',
        ?int $failAfter = null,
    ): System {
        $this->recorded = [];

        return new class ($this->recorded, $listOutputs, $failingCommand, $failureMessage, $failAfter) extends System {
            /** @var list<array{argv: list<string>, successful: bool, output: string}> */
            private array $recorded;

            private int $matched = 0;

            /**
             * @param list<array{argv: list<string>, successful: bool, output: string}> $recorded
             * @param array<string, string> $listOutputs
             */
            public function __construct(
                array &$recorded,
                private array $listOutputs,
                private ?string $failingCommand,
                private string $failureMessage,
                private ?int $failAfter,
            ) {
                $this->recorded = &$recorded;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $request = is_array($cmd) ? array_values($cmd) : [$cmd];
                $argv = LocalRoot::plain($request);
                $output = '';
                if (($argv[0] ?? null) === 'ls') {
                    $output = $this->listOutputs[$argv[3] ?? ''] ?? '';
                }
                $fails = $this->fails($argv);
                $this->recorded[] = ['argv' => $request, 'successful' => !$fails, 'output' => $output];

                return new class ($fails, $output, $this->failureMessage) extends Process {
                    public function __construct(private bool $fails, private string $out, private string $message)
                    {
                        parent::__construct(['php', '-r', '']);
                    }

                    public function isSuccessful(): bool
                    {
                        return !$this->fails;
                    }

                    public function getOutput(): string
                    {
                        return $this->out;
                    }

                    public function getErrorOutput(): string
                    {
                        return $this->fails ? $this->message : '';
                    }
                };
            }

            /** @param list<string> $argv */
            private function fails(array $argv): bool
            {
                if ($this->failingCommand === null || !in_array($this->failingCommand, $argv, true)) {
                    return false;
                }

                return $this->failAfter === null || ++$this->matched === $this->failAfter + 1;
            }
        };
    }
}
