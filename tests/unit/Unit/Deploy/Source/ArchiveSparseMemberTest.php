<?php

namespace Tests\Unit\Deploy\Source;

use App\Lib\Deploy\Source\ArchiveSafety;
use PHPUnit\Framework\TestCase;

/**
 * A tar's sparse member is stored as its data and a map of its holes: `truncate -s 700M big.img; tar --sparse -czf`
 * made a 173-byte archive the stream count read as a few kilobytes, and the deploy wrote 701 MB. The
 * listing declares the whole size, so the declared total is held to the stream's ratio.
 */
class ArchiveSparseMemberTest extends TestCase
{
    /** `tar --quoting-style=escape -tvzf` of that archive. */
    private const SPARSE_LISTING = <<<'LISTING'
        -rw-rw-r-- agent/agent 734003200 2026-12-11 00:24 big.img
        -rw-rw-r-- agent/agent         3 2026-12-11 00:24 index.html
        LISTING;

    public function test_a_tiny_archive_declaring_a_huge_member_is_refused_for_its_ratio(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/more than 200 times its own size/');

        ArchiveSafety::assertUncompressedSizeWithin(self::SPARSE_LISTING, archiveBytes: 173);
    }

    public function test_the_same_listing_in_an_archive_of_a_matching_size_passes(): void
    {
        // 734 MB declared in a 10 MB archive is 70 times its size: a real, compressible tree.
        ArchiveSafety::assertUncompressedSizeWithin(self::SPARSE_LISTING, archiveBytes: 10 * 1024 * 1024);

        $this->addToAssertionCount(1);
    }

    public function test_a_small_tree_in_a_small_archive_passes_whatever_the_ratio(): void
    {
        // Below the 64 MB floor nothing is refused for its ratio, as the stream count does.
        $listing = "-rw-rw-r-- agent/agent 60000000 2026-12-11 00:24 zeros.bin\n";

        ArchiveSafety::assertUncompressedSizeWithin($listing, archiveBytes: 100);

        $this->addToAssertionCount(1);
    }
}
