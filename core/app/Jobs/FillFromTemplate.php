<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Backup\Template\WordPressAdmin;
use App\Models\BackupContainer;
use App\Models\User;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/** The fill behind an empty project filled from a template ({@see TemplateRestore::queueFill()}), put back to empty when it fails. */
class FillFromTemplate implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /** @param  array<string, mixed>|null  $admin  {@see WordPressAdmin::sealed()} */
    public function __construct(
        public int $containerId,
        public string $name,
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
            $container = BackupContainer::query()->find($this->containerId)
                ?? throw new RuntimeException('The backup store of this template no longer exists.');

            $this->logTask("Restoring template '{$this->name}' into {$this->targetUsername}");
            $outcome = app(TemplateRestore::class)->fillProject($container, $this->name, $this->manifestSha256, $target, WordPressAdmin::unsealed($this->admin));
            $this->task()?->mergeDetails($outcome);
        });
    }

    public function failed(?Throwable $e): void
    {
        $target = User::findByUsername($this->targetUsername);
        if ($target !== null && ! in_array($target->asyncStatus()['restore'] ?? null, ['completed', 'failed'], true)) {
            $target->markRestoreFailed($e?->getMessage() ?? 'Fill from the template failed');
        }
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Fill from the template failed'));
        }
    }
}
