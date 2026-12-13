<?php

namespace Tests\Unit\Deploy;

use App\System\Project\Dind\AppHealth;
use PHPUnit\Framework\TestCase;

/**
 * A crash-looping app the client stopped keeps its last exit code (1); a stop asked through the API makes it a stopped
 * app, not one that is restarting.
 */
class AppStoppedByRequestTest extends TestCase
{
    public function test_a_crash_looping_app_stopped_on_request_is_stopped_not_restarting(): void
    {
        $row = '{"Name":"project-app-1","Service":"app","State":"exited","Status":"Exited (1) 29 seconds ago","ExitCode":1}';

        $check = AppHealth::stoppedFrom($row, [], [], true);

        $this->assertSame(AppHealth::CHECK_APP_STOPPED, $check['id'] ?? null);
        $this->assertStringContainsString('app (Exited (1) 29 seconds ago)', (string) ($check['detail'] ?? ''));
    }
}
