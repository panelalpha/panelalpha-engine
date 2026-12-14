<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use PHPUnit\Framework\TestCase;

/**
 * A build's ENOSPC is the server's disk: the project's disk limit stops a deploy with its own sentence, and a quota
 * fails with "Disk quota exceeded". Sending the client to their plan cannot fix a full server.
 */
class BuildOutOfHostDiskTest extends TestCase
{
    public function test_a_build_out_of_disk_names_the_server_not_the_plan(): void
    {
        $sentence = (string) DeployFailureExplainer::explain("#12 ERROR: failed to copy files: write /var/lib/docker/tmp/layer: no space left on device\n");

        $this->assertStringStartsWith('The build ran out of disk space', $sentence);
        $this->assertStringContainsString('server', $sentence);
        $this->assertStringNotContainsString('plan', $sentence);
        $this->assertStringNotContainsString('account', $sentence);
    }
}
