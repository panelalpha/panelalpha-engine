<?php

namespace Tests\Unit\Deploy\Telemetry;

use App\Lib\Deploy\Telemetry\CheckoutFacts;
use PHPUnit\Framework\TestCase;
use Tests\Support\CheckoutFactsFixtures;

/**
 * Reading the repository off the disk instead of out of the account record. The scripted runner covers each answer git
 * can give, including a broken checkout's; the real-repository test confirms git's actual output format.
 */
class CheckoutFactsTest extends TestCase
{
    use CheckoutFactsFixtures;

    private const DIR = '/home/acme7x/project';

    public function test_a_checkout_reports_what_the_build_had_to_work_with(): void
    {
        $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository()));

        $this->assertTrue($facts['present']);
        $this->assertSame('https://github.com/vercel/next.js.git', $facts['remote']);
        $this->assertSame('main', $facts['branch']);
        $this->assertSame('0d2f3a4b5c6d7e8f90a1b2c3d4e5f60718293a4b', $facts['commit']);
        $this->assertSame(1756000000, $facts['committed_at']);
        $this->assertTrue($facts['shallow']);
        $this->assertFalse($facts['detached']);
    }

    public function test_a_directory_that_is_not_a_repository_answers_once_and_stops(): void
    {
        // The common case -- an archive upload -- so it must cost one process,
        // not five against a tree that has no .git in it.
        $facts = CheckoutFacts::read(self::DIR, $this->runner([], $seen));

        $this->assertSame(['present' => false], $facts);
        $this->assertSame([CheckoutFacts::IS_WORK_TREE], $seen);
    }

    public function test_no_directory_is_not_a_repository_either(): void
    {
        $ran = false;
        $facts = CheckoutFacts::read('  ', function () use (&$ran) {
            $ran = true;

            return null;
        });

        $this->assertSame(['present' => false], $facts);
        $this->assertFalse($ran, 'nothing may be executed for an empty path');
    }

    public function test_every_read_runs_inside_the_directory_it_was_given(): void
    {
        $dirs = [];
        CheckoutFacts::read(self::DIR.'/', function (string $read, string $dir) use (&$dirs): ?string {
            $dirs[] = $dir;

            return $read === CheckoutFacts::IS_WORK_TREE ? 'true' : null;
        });

        $this->assertCount(5, $dirs);
        $this->assertSame([self::DIR], array_values(array_unique($dirs)));
    }

    public function test_a_detached_head_reports_no_branch_and_says_why(): void
    {
        $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository([
            CheckoutFacts::BRANCH => "HEAD\n",
        ])));

        $this->assertNull($facts['branch']);
        $this->assertTrue($facts['detached']);
    }

    /**
     * A `git init` nothing was ever committed into: HEAD does not resolve, so
     * `log -1` fails outright and takes both fields with it.
     */
    public function test_an_unborn_head_loses_the_commit_but_not_the_repository(): void
    {
        $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository([
            CheckoutFacts::HEAD_COMMIT => null,
            CheckoutFacts::BRANCH => "HEAD\n",
        ])));

        $this->assertTrue($facts['present']);
        $this->assertNull($facts['commit']);
        $this->assertNull($facts['committed_at']);
        // Nothing is checked out because nothing was ever committed, which is
        // not the same thing as a deploy that resolved a tag.
        $this->assertFalse($facts['detached']);
    }

    public function test_a_commit_line_git_did_not_write_is_refused_rather_than_parsed(): void
    {
        foreach (['deadbeef 1756000000', 'not a sha at all', '', '0d2f3a4b5c6d7e8f90a1b2c3d4e5f60718293a4b'] as $line) {
            $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository([
                CheckoutFacts::HEAD_COMMIT => $line,
            ])));

            $this->assertNull($facts['commit'], "accepted: {$line}");
            $this->assertNull($facts['committed_at'], "accepted: {$line}");
        }
    }

    /**
     * The engine clones through GIT_ASKPASS, so its own checkouts have a clean
     * remote. One somebody pushed or restored themselves may not, and a token
     * written into .git/config must not survive being read out of it.
     */
    public function test_a_credential_in_the_remote_does_not_leave_the_checkout(): void
    {
        $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository([
            CheckoutFacts::REMOTE_URL => "https://acme:ghp_secrettoken@github.com/acme/portal.git\n",
        ])));

        $this->assertSame('https://github.com/acme/portal.git', $facts['remote']);
        $this->assertStringNotContainsString('ghp_secrettoken', (string) json_encode($facts));
    }

    public function test_a_repository_with_no_remote_is_still_a_repository(): void
    {
        $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository([
            CheckoutFacts::REMOTE_URL => "\n",
        ])));

        $this->assertTrue($facts['present']);
        $this->assertNull($facts['remote']);
    }

    public function test_a_branch_name_nobody_could_have_typed_is_truncated(): void
    {
        $facts = CheckoutFacts::read(self::DIR, $this->runner($this->repository([
            CheckoutFacts::BRANCH => str_repeat('b', 400),
        ])));

        $this->assertSame(CheckoutFacts::MAX_BRANCH_BYTES, strlen((string) $facts['branch']));
    }

    public function test_each_read_is_git_in_the_checkout_with_the_settings_that_start_a_program_off(): void
    {
        $this->assertSame(
            ['git', '-c', 'safe.directory=/home/u/my project', '-c', 'core.fsmonitor=false', '-c', 'log.showSignature=false',
                '-C', '/home/u/my project', 'log', '-1', '--format=%H %ct'],
            CheckoutFacts::command(CheckoutFacts::HEAD_COMMIT, '/home/u/my project'),
        );
        foreach ([CheckoutFacts::IS_WORK_TREE, CheckoutFacts::REMOTE_URL, CheckoutFacts::BRANCH, CheckoutFacts::IS_SHALLOW] as $read) {
            $this->assertSame(['git', '-c', 'safe.directory='.self::DIR], array_slice(CheckoutFacts::command($read, self::DIR), 0, 3));
        }
    }

    public function test_a_name_that_is_no_read_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CheckoutFacts::command('--exec-path=/tmp', self::DIR);
    }
}
