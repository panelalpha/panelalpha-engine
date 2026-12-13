<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Filesystem;
use PHPUnit\Framework\TestCase;

/**
 * logins.conf holds every account's SFTP password hash. The sftp container reads it as root; nobody else may, or a
 * tenant that gets any host file read (its own site serving a link, a backup of the engine directory) cracks the
 * others' passwords offline.
 */
class SftpLoginsModeTest extends TestCase
{
    public function test_the_logins_file_is_written_for_root_alone(): void
    {
        $system = $this->recordingSystem();

        $system->sftp()->writeLogins("alice_sftp:\$6\$salt\$hash:1001:1001:/home/alice:\n");

        $this->assertCount(1, $system->writes);
        [$path, $chown, $chmod] = $system->writes[0];
        $this->assertSame('/opt/engine/config/sftp/logins.conf', $path);
        $this->assertSame('0600', $chmod);
        $this->assertNull($chown, 'the broker writes it as root; no owner is handed out');
    }

    /** A System that records every write instead of asking the broker. */
    private function recordingSystem(): System
    {
        return new class extends System {
            /** @var list<array{string, ?string, ?string}> */
            public array $writes = [];

            public function engineDirPath(): string
            {
                return '/opt/engine';
            }

            public function composeFilePath(): string
            {
                return '/opt/engine/docker-compose.yml';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): \Symfony\Component\Process\Process
            {
                return \Symfony\Component\Process\Process::fromShellCommandline('true');
            }

            public function filesystem(): Filesystem
            {
                $system = $this;

                return new class ($system) extends Filesystem {
                    public function __construct(private readonly System $recorder)
                    {
                        parent::__construct($recorder);
                    }

                    public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        $this->recorder->writes[] = [$path, $chown, $chmod];
                    }
                };
            }
        };
    }
}
