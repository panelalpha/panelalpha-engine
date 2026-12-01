<?php

namespace Tests\Unit\System\Project\Backup;

use App\System\Project\Backup\HostArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The members of a template's archive root may unpack on the host, as `tar -tv` lists them. */
class HostArchiveTest extends TestCase
{
    #[DataProvider('members')]
    public function test_a_member(string $line, ?string $refusal): void
    {
        $this->assertSame($refusal, HostArchive::refusalOf('files.tar.gz', $line));
    }

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function members(): iterable
    {
        $notAFile = 'files.tar.gz holds a member that is not a file, a folder or a link.';
        $setId = 'files.tar.gz holds a setuid or setgid file.';

        yield 'a file' => ['-rw-r--r-- 1201/1201       12 2026-11-30 12:00 project/index.php', null];
        yield 'a folder' => ['drwxr-xr-x 1201/1201        0 2026-11-30 12:00 project/', null];
        yield 'a setgid folder' => ['drwxr-sr-x 1201/1201        0 2026-11-30 12:00 project/shared/', null];
        yield 'a link' => ['lrwxrwxrwx 1201/1201        0 2026-11-30 12:00 project/current -> releases/1', null];
        yield 'a hard link' => ['hrw-r--r-- 1201/1201        0 2026-11-30 12:00 project/b link to project/a', null];
        yield 'a setuid file' => ['-rwsr-xr-x 0/0        12 2026-11-30 12:00 project/su', $setId];
        yield 'a setgid file' => ['-rwxr-sr-x 0/0        12 2026-11-30 12:00 project/sg', $setId];
        yield 'a block device' => ['brw-r--r-- 0/0        8,0 2026-11-30 12:00 project/sda', $notAFile];
        yield 'a character device' => ['crw-rw-rw- 0/0        1,3 2026-11-30 12:00 project/null', $notAFile];
        yield 'a fifo' => ['prw-r--r-- 1201/1201        0 2026-11-30 12:00 project/pipe', $notAFile];
        yield 'a line tar did not write' => ['garbage', $notAFile];
    }
}
