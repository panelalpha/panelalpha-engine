<?php

namespace Tests\Integration\Backup;

use App\Jobs\CreateBackup;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupSchedule;
use App\Models\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A clock jumped a day forward: one schedule makes one backup per occurrence, not the missed one and today's a minute
 * apart.
 */
class ScheduledBackupClockJumpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_day_forward_jump_just_before_the_occurrence_takes_one_backup(): void
    {
        $schedule = $this->schedule('41 8 * * *', '2026-12-13 08:41:00');

        Carbon::setTestNow(Carbon::parse('2026-12-14 08:40:11', 'UTC'));
        $this->artisan('backups:run-scheduled')->assertExitCode(0);
        // The backup finishes within the minute, so the project is idle at 08:41.
        Task::query()->update(['status' => Task::STATUS_COMPLETED]);
        Carbon::setTestNow(Carbon::parse('2026-12-14 08:41:06', 'UTC'));
        $this->artisan('backups:run-scheduled')->assertExitCode(0);

        $this->assertSame(1, BackupRecord::query()->count());
        Queue::assertPushed(CreateBackup::class, 1);
        $this->assertSame('2026-12-15 08:41:00', $schedule->refresh()->next_run_at?->format('Y-m-d H:i:s'));
    }

    public function test_a_run_a_few_minutes_late_keeps_the_next_occurrence(): void
    {
        $schedule = $this->schedule('41 8 * * *', '2026-12-13 08:41:00');

        Carbon::setTestNow(Carbon::parse('2026-12-13 08:45:00', 'UTC'));
        $this->artisan('backups:run-scheduled')->assertExitCode(0);

        $this->assertSame(1, BackupRecord::query()->count());
        $this->assertSame('2026-12-14 08:41:00', $schedule->refresh()->next_run_at?->format('Y-m-d H:i:s'));
    }

    private function schedule(string $cron, string $due): BackupSchedule
    {
        $user = $this->makeUser('alice', ['template' => 'default']);
        $container = new BackupContainer;
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = sys_get_temp_dir().'/pa-scheduled-clock-jump';
        $container->credentials = null;
        $container->save();

        $schedule = new BackupSchedule;
        $schedule->user_id = $user->id;
        $schedule->container_id = $container->id;
        $schedule->cron = $cron;
        $schedule->keep_last = 3;
        $schedule->files = true;
        $schedule->databases = true;
        $schedule->enabled = true;
        $schedule->next_run_at = Carbon::parse($due, 'UTC');
        $schedule->save();

        return $schedule;
    }
}
