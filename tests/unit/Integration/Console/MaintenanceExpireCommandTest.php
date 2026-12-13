<?php

namespace Tests\Integration\Console;

use App\System;
use App\System\Project\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\Support\InMemoryDatabase;
use Tests\Support\MaintenanceTestSystem;
use Tests\TestCase;

class MaintenanceExpireCommandTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private MaintenanceTestSystem $system;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->root = sys_get_temp_dir().'/pa-maintenance-expire-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->system = new MaintenanceTestSystem($this->root);
        $this->app->instance(System::class, $this->system);
    }

    protected function tearDown(): void
    {
        @rmdir($this->root.'/webserver-config/maintenance');
        @rmdir($this->root.'/webserver-config');
        @rmdir($this->root);
        parent::tearDown();
    }

    public function test_an_expired_window_is_turned_off_without_an_api_call(): void
    {
        $user = $this->makeUser('expired', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_ends_at' => now()->subMinute()->toIso8601String(),
        ]);

        $exit = Artisan::call('maintenance:expire');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Maintenance ended for 'expired'.", Artisan::output());
        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
        $this->assertTrue($this->system->rebuilt);
    }

    public function test_a_window_still_running_is_left_alone(): void
    {
        $user = $this->makeUser('running', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_ends_at' => now()->addHour()->toIso8601String(),
        ]);

        $exit = Artisan::call('maintenance:expire');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('No maintenance window has expired.', Artisan::output());
        $this->assertTrue(MaintenanceMode::isEnabled($user->fresh()));
        $this->assertFalse($this->system->rebuilt);
    }

    public function test_a_window_without_an_end_is_left_alone(): void
    {
        $user = $this->makeUser('open', [
            'template' => 'dind',
            'maintenance_enabled' => true,
        ]);

        Artisan::call('maintenance:expire');

        $this->assertTrue(MaintenanceMode::isEnabled($user->fresh()));
    }

    /** The window is kept until the reload succeeds, so the next run has it to select again. */
    public function test_an_expiry_that_cannot_be_applied_is_logged_and_tried_again_on_the_next_run(): void
    {
        Log::spy();
        $user = $this->makeUser('expired', [
            'template' => 'dind',
            'maintenance_enabled' => true,
            'maintenance_ends_at' => now()->subMinute()->toIso8601String(),
        ]);
        $this->system->reloadFailures = 1;

        $this->assertSame(1, Artisan::call('maintenance:expire'));
        $this->assertTrue(MaintenanceMode::isEnabled($user->fresh()));
        Log::shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message): bool => str_contains($message, "Could not end maintenance for 'expired'")
                && str_contains($message, 'apachectl')
        );

        $this->assertSame(0, Artisan::call('maintenance:expire'));
        $this->assertFalse(MaintenanceMode::isEnabled($user->fresh()));
    }
}
