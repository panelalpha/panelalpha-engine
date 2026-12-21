<?php

namespace Tests\Unit\System\Project\Git;

use App\System\Project\Git\Commands;
use App\System\Project\Git\GitCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A fetch never goes into a submodule: its remote is the checkout's own config, and no address pin covers it. */
final class CommandsSubmodulesTest extends TestCase
{
    /** @return iterable<string, array{\Closure(Commands): GitCommand}> */
    public static function fetches(): iterable
    {
        yield 'tags' => [fn (Commands $git): GitCommand => $git->fetchTags()];
        yield 'unshallow' => [fn (Commands $git): GitCommand => $git->fetchUnshallow()];
        yield 'shallow' => [fn (Commands $git): GitCommand => $git->fetchShallow('0123456789abcdef0123456789abcdef01234567')];
        yield 'origin' => [fn (Commands $git): GitCommand => $git->fetchOrigin()];
        yield 'branch' => [fn (Commands $git): GitCommand => $git->fetchBranch('main')];
        yield 'deepen' => [fn (Commands $git): GitCommand => $git->deepen(10, 'main')];
    }

    /** @param \Closure(Commands): GitCommand $fetch */
    #[DataProvider('fetches')]
    public function test_a_fetch_does_not_recurse_into_submodules(\Closure $fetch): void
    {
        $argv = $fetch(new Commands('/home/u/public_html'))->argv();

        $at = array_search('fetch.recurseSubmodules=false', $argv, true);
        $this->assertIsInt($at);
        $this->assertSame('-c', $argv[$at - 1]);
        $this->assertLessThan(array_search('fetch', $argv, true), $at);
    }
}
