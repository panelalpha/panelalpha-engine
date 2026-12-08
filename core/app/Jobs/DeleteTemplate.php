<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Backup\Template\TemplateRemoval;
use App\Models\BackupContainer;
use App\Support\JobBudget;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/** The delete behind {@see TemplateRemoval}. */
class DeleteTemplate implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct(
        public int $containerId,
        public string $name,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $container = BackupContainer::query()->find($this->containerId)
                ?? throw new RuntimeException('The backup store of this template no longer exists.');

            app(TemplateRemoval::class)->remove($container, $this->name);
        });
    }

    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Template delete failed'));
        }
    }
}
