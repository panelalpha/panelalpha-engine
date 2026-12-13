<?php

namespace Tests\Integration\Deploy\Source;

use App\Lib\Deploy\Source\UploadedArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * An extraction that fails past the account's quota: the file manager answered with unzip's own
 * "Continue? (y/n/^C)" dialogue, or with one "Disk quota exceeded" line per member, a 601 KB body for 45 000 files.
 */
class UploadedArchiveOutOfSpaceTest extends TestCase
{
    private const STAGED = '/home/.panelalpha-unzip-stage/ab12/site.zip';

    /** @return iterable<string, array{string}> */
    public static function outOfSpace(): iterable
    {
        yield 'unzip, disk full' => ["Archive:  ".self::STAGED."\n  inflating: filler200.bin\nfiller200.bin:  write error (disk full?).  Continue? (y/n/^C) \nwarning:  filler200.bin is probably truncated\n"];
        yield 'unzip, inode limit' => [str_repeat("error:  cannot create h44bq-inode-1.txt\n        Disk quota exceeded\n", 300)];
        yield 'tar' => ["tar: big.bin: Wrote only 512 of 10240 bytes\ntar: big.bin: Cannot write: No space left on device\n"];
    }

    #[DataProvider('outOfSpace')]
    public function test_an_extraction_out_of_space_is_named_in_one_short_message(string $said): void
    {
        $archive = UploadedArchive::confined('/home/alice/site.zip', true);

        try {
            $archive->assertExtracted(self::ended(50, $said), self::STAGED);
            $this->fail('the failed extraction was accepted');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'Could not unpack site.zip: the account ran out of disk space or reached its file (inode) limit while extracting. '
                .'Free some space or files, or raise the limit, and try again.',
                $e->getMessage(),
            );
        }
    }

    public function test_a_long_failure_quotes_its_first_lines_only(): void
    {
        $archive = UploadedArchive::confined('/home/alice/site.zip', true);
        $said = '';
        for ($i = 1; $i <= 200; $i++) {
            $said .= "error: cannot create file-{$i}.txt Permission denied\n";
        }

        try {
            $archive->assertExtracted(self::ended(50, $said), self::STAGED);
            $this->fail('the failed extraction was accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('Could not unpack site.zip: error: cannot create file-1.txt Permission denied', $e->getMessage());
            $this->assertStringEndsWith('file-10.txt Permission denied (and 190 more lines)', $e->getMessage());
            $this->assertLessThan(1000, strlen($e->getMessage()));
        }
    }

    private static function ended(int $code, string $stderr): Process
    {
        $process = new Process(['sh', '-c', 'printf %s "$1" >&2; exit "$0"', (string) $code, $stderr]);
        $process->run();

        return $process;
    }
}
