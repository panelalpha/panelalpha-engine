<?php

namespace Tests\Integration\System\Services;

use App\System;
use App\System\Services\Exim;
use Symfony\Component\Process\Process;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The test hides what a peer that is not an SMTP server answered, but Exim's `cmdlog:` line still carried its first
 * bytes: `'SSH-'`, `'HTTP'`, `'220:EHLO:garb'`.
 */
class EximTestEmailCmdlogTest extends TestCase
{
    public function test_the_cmdlog_line_keeps_only_commands_and_reply_codes(): void
    {
        $peer = TestNetwork::PRIVATE_10;
        $stderr = "Connecting to {$peer} [{$peer}]:22 ...\n  SMTP<< SSH-2.0-OpenSSH_9.6p1\n  SMTP(close)>>\ncmdlog: 'SSH-'\n"
            ."Connecting to {$peer} [{$peer}]:80 ...\ncmdlog: 'HTTP'\n"
            ."Connecting to {$peer} [{$peer}]:2525 ...\ncmdlog: '220:EHLO:garb'\n"
            ."cmdlog: '220:EHLO:250-:MAIL|:RCPT|:DATA:250:250:354:.:250:QUIT+:221'\n"
            ."LOG: MAIN\n  == a@example.org R=smarthost T=remote_smtp_smarthost defer (-19) H={$peer} [{$peer}]: Malformed SMTP reply in response to initial connection: SSH-2.0-OpenSSH_9.6p1\n";

        $result = (new Exim($this->systemPrinting($stderr)))->sendTestEmail('a@example.org');

        $this->assertStringNotContainsString('SSH-', $result['stderr']);
        $this->assertStringNotContainsString('HTTP', $result['stderr']);
        $this->assertStringNotContainsString('garb', $result['stderr']);
        $this->assertStringContainsString("cmdlog: '220:EHLO:[not shown]'", $result['stderr']);
        $this->assertStringContainsString("cmdlog: '220:EHLO:250-:MAIL|:RCPT|:DATA:250:250:354:.:250:QUIT+:221'", $result['stderr']);
        $this->assertSame('deferred', $result['status']);
    }

    private function systemPrinting(string $stderr): System
    {
        return new class ($stderr) extends System {
            public function __construct(private string $stderr)
            {
            }

            public function composeFilePath(): string
            {
                return '/opt/panelalpha/shared-hosting/docker-compose.yml';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(['sh', '-c', 'printf "%s" "$0" >&2', $this->stderr]);
                $process->run();

                return $process;
            }
        };
    }
}
