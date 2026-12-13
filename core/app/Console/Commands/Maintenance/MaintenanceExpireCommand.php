<?php

namespace App\Console\Commands\Maintenance;

use App\Models\User;
use App\System\Project\MaintenanceMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class MaintenanceExpireCommand extends Command
{
    protected $signature = 'maintenance:expire';

    protected $description = 'Turn off maintenance windows whose ends_at has passed';

    /**
     * A failure is logged with its cause, as the scheduler logs only the exit code. The window stays stored, so the
     * next run tries it again.
     */
    public function handle(): int
    {
        $failed = false;
        $ended = 0;

        foreach ($this->expiredProjects() as $user) {
            try {
                if (! MaintenanceMode::endIfExpired($user)) {
                    continue;
                }
                $ended++;
                $this->info("Maintenance ended for '{$user->username}'.");
            } catch (Throwable $e) {
                $failed = true;
                $message = "Could not end maintenance for '{$user->username}': {$e->getMessage()}";
                $this->error($message);
                Log::error($message.' It is tried again on the next scheduled run.');
            }
        }

        if ($ended === 0) {
            $this->info('No maintenance window has expired.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return iterable<User>
     */
    private function expiredProjects(): iterable
    {
        $projects = User::query()
            ->whereJsonContains('details->maintenance_enabled', true)
            ->get();

        foreach ($projects as $user) {
            if (MaintenanceMode::hasExpired($user)) {
                yield $user;
            }
        }
    }
}
