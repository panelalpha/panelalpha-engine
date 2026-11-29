<?php

namespace Tests\Unit\System;

use App\System;
use App\System\EnginePaths;
use App\System\Services\PureFtpd;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;

/** The password hash read out of `pure-pw show`. */
class PureFtpdPasswordHashTest extends TestCase
{
    private const SHOW = <<<'TXT'

        Login              : alice_ftp
        Password           : $6$rounds=5000$salt$hashedvalue
        UID                : 1001 (alice)
        GID                : 1001 (alice)
        Directory          : /home/alice/./
        TXT;

    public function test_the_hash_is_the_password_line_of_pure_pw_show(): void
    {
        $this->assertSame('$6$rounds=5000$salt$hashedvalue', (new PureFtpd($this->answering(FakeProcess::ok(self::SHOW))))->passwordHash('alice_ftp'));
    }

    public function test_a_login_pure_ftpd_does_not_have_has_no_hash(): void
    {
        $this->assertNull((new PureFtpd($this->answering(FakeProcess::of(16))))->passwordHash('nobody'));
    }

    public function test_output_without_a_password_line_has_no_hash(): void
    {
        $this->assertNull((new PureFtpd($this->answering(FakeProcess::ok("Login : alice_ftp\n"))))->passwordHash('alice_ftp'));
    }

    private function answering(Process $process): System
    {
        return new class ($process) extends System {
            public function __construct(private Process $process)
            {
            }

            public function composeFilePath(): string
            {
                return EnginePaths::ENGINE_DIR . '/docker-compose.yml';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return $this->process;
            }
        };
    }
}
