<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployLogReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeployLogReaderFixtures;

/**
 * Parsed views over one deploy's JSON-lines log: the panel pages forward from an offset, telemetry reads the other end
 * without the total, and the build breakdown needs the whole file, since a `#N [x/y] <cmd>` and its `#N DONE <s>` can
 * be thousands of lines apart.
 */
class DeployLogReaderTest extends TestCase
{
    use DeployLogReaderFixtures;

    public function test_a_log_that_is_not_there_reads_as_empty(): void
    {
        $reader = new DeployLogReader($this->path);

        $this->assertSame([], $reader->entries());
        $this->assertSame([], $reader->tail(10));
        $this->assertSame(['lines' => [], 'next_offset' => 0, 'more' => false], $reader->page());
    }
}
