<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\TreeListing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** What a build wrote is what it added or changed against the files listed before it ran, whatever their times say. */
class TreeListingTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-listing-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_a_file_added_after_the_listing_was_written_even_with_an_old_time(): void
    {
        $listing = TreeListing::of($this->dir);
        $this->write('dist/index.html', 'page', 1_000);

        $this->assertTrue($listing->changedSince('dist/index.html', $this->dir.'/dist/index.html'));
    }

    public function test_a_file_left_as_it_was_listed_was_not_written(): void
    {
        $this->write('dist/index.html', 'page', 1_000);
        $listing = TreeListing::of($this->dir);

        $this->assertFalse($listing->changedSince('dist/index.html', $this->dir.'/dist/index.html'));
    }

    public function test_a_file_changed_in_size_or_time_was_written(): void
    {
        $this->write('a.html', 'page', 1_000);
        $this->write('b.html', 'page', 1_000);
        $listing = TreeListing::of($this->dir);
        $this->write('a.html', 'longer page', 1_000);
        $this->write('b.html', 'page', 2_000);

        $this->assertTrue($listing->changedSince('a.html', $this->dir.'/a.html'));
        $this->assertTrue($listing->changedSince('b.html', $this->dir.'/b.html'));
    }

    public function test_dependencies_and_build_caches_are_not_listed(): void
    {
        $this->write('node_modules/x/index.js', 'x', 1_000);
        $this->write('.next/cache/webpack/a.pack', 'x', 1_000);
        $this->write('.next/BUILD_ID', 'x', 1_000);

        $this->assertSame(1, TreeListing::of($this->dir)->count());
    }

    public function test_a_link_is_never_written(): void
    {
        $this->write('elsewhere.html', 'x', 1_000);
        $listing = TreeListing::of($this->dir);
        symlink($this->dir.'/elsewhere.html', $this->dir.'/index.html');

        $this->assertFalse($listing->changedSince('index.html', $this->dir.'/index.html'));
    }

    private function write(string $relative, string $contents, int $mtime): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
        touch($path, $mtime);
    }
}
