<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\AppLauncher;
use App\System\Project\Dind\InnerDocker;
use App\System\Project\Dind\ShellOperations;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * next/font/google fetches each font file once, so one failed request to Google Fonts fails `next build` (prompts.chat on
 * GO!, PA-357). That build gets one more try; nothing is reclaimed for it. A booted app, because the retry records a
 * Telemetry signal.
 */
class AppLauncherDownloadRetryTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    public function test_a_failed_google_fonts_download_is_built_once_more(): void
    {
        $this->retry($this->failed(
            "#15 116.9     at <unknown> ([next]/internal/font/google/noto_sans_arabic_6296071f.module.css:9:9)\n"
            .'#15 ERROR: process "/bin/sh -c npm run build" did not complete successfully: exit code: 1'
        ));

        $this->assertSame(['compose up'], $this->calls);
    }

    public function test_a_build_that_failed_for_another_reason_is_not_retried(): void
    {
        $this->retry($this->failed("Module not found: Can't resolve '@/components/missing'\nexit code: 1"));

        $this->assertSame([], $this->calls);
    }

    public function test_a_full_disk_is_reclaimed_and_not_retried_a_second_time_for_the_download(): void
    {
        $this->retry($this->failed(
            "ENOSPC: no space left on device\n"
            .'    at <unknown> ([next]/internal/font/google/inter_59dee874.module.css:9:9)'
        ));

        $this->assertSame(['reclaimStorage', 'compose up'], $this->calls);
    }

    private function failed(string $output): Process
    {
        $process = new Process(['sh', '-c', 'printf "%s\n" "$OUT" >&2; exit 1'], null, ['OUT' => $output]);
        $process->run();

        return $process;
    }

    private function retry(Process $failed): void
    {
        (new \ReflectionMethod(AppLauncher::class, 'retryOnce'))->invoke($this->launcher(), $failed, ['up', '-d'], fn () => null);
    }

    private function launcher(): AppLauncher
    {
        $calls = &$this->calls;
        $inner = $this->createStub(InnerDocker::class);
        $inner->method('canAggressivelyReclaim')->willReturn(true);
        $inner->method('reclaimStorage')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'reclaimStorage';
        });

        $system = new class ($calls) extends System {
            /** @param list<string> $calls */
            public function __construct(private array &$calls)
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->calls[] = 'compose up';
                $process = new Process(['true']);
                $process->run();

                return $process;
            }
        };

        $user = new User();
        $user->username = 'fontretry-' . bin2hex(random_bytes(4));

        $project = $this->createStub(Dind::class);
        $project->method('innerDocker')->willReturn($inner);
        $project->method('system')->willReturn($system);
        $project->method('username')->willReturn($user->username);
        $project->method('userModel')->willReturn($user);
        $project->method('composeFilePath')->willReturn('/users/acme/docker-compose.yml');
        $project->method('userAppComposeFileToRun')->willReturn('/home/acme/project/docker-compose.panelalpha.yml');
        $project->method('shell')->willReturn(new ShellOperations($project));

        return new AppLauncher($project);
    }
}
