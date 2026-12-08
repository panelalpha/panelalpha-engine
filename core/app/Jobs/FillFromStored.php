<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Backup\Stored\RecordedSource;
use App\Lib\Backup\Stored\StoredLocation;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Backup\Template\WordPressAdmin;
use App\Models\User;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/** The fill behind an empty project filled from a template or a backup in a store ({@see TemplateRestore::queueFill()}), put back to empty when it fails. */
class FillFromStored implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /**
     * @param  array<string, mixed>  $source  the template or the project's backup, as {@see StoredLocation::source()} records it
     * @param  array<string, mixed>|null  $admin  {@see WordPressAdmin::sealed()}
     */
    public function __construct(
        public array $source,
        public string $manifestSha256,
        public string $targetUsername,
        public ?array $admin = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $target = User::findByUsername($this->targetUsername)
                ?? throw new RuntimeException("Project '{$this->targetUsername}' no longer exists.");
            $location = RecordedSource::location($this->source);

            $this->logTask('Restoring '.$location->label()." into {$this->targetUsername}");
            $outcome = app(TemplateRestore::class)->fillProject($location, $this->manifestSha256, $target, WordPressAdmin::unsealed($this->admin));
            $this->task()?->mergeDetails($outcome);
        });
    }

    public function failed(?Throwable $e): void
    {
        $target = User::findByUsername($this->targetUsername);
        if ($target !== null && ! in_array($target->asyncStatus()['restore'] ?? null, ['completed', 'failed'], true)) {
            $target->markRestoreFailed($e?->getMessage() ?? 'Fill from the backup store failed');
        }
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Fill from the backup store failed'));
        }
    }
}
