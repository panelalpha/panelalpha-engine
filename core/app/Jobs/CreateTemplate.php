<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Backup\Template\TemplateCreation;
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

/** The capture behind {@see TemplateCreation}; the finished task carries the template's store, name and size, never its manifest. */
class CreateTemplate implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    public function __construct(
        public string $username,
        public int $containerId,
        public string $name,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            $project = User::findByUsername($this->username)
                ?? throw new RuntimeException("Project '{$this->username}' no longer exists.");
            $container = BackupContainer::query()->find($this->containerId)
                ?? throw new RuntimeException('The backup store this template was queued for no longer exists.');

            $this->logTask("Writing project {$this->username} as template '{$this->name}'");
            $template = app(TemplateCreation::class)->create($project, $container, $this->name, $this->taskId);
            $this->task()?->mergeDetails($template);
            $this->logTask("Template '{$this->name}' written, {$template['size_bytes']} bytes");
        });
    }

    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Template creation failed'));
        }
    }
}
