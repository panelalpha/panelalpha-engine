<?php

namespace App\Jobs;

use App\Jobs\Concerns\AttachTask;
use App\Lib\Project\ProjectFiller;
use App\Models\User;
use App\Support\JobBudget;
use App\System;
use App\System\Project\Dind\CopyVolumes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * The copy behind {@see ProjectFiller}: an empty project filled with a copy of another, put back to empty when it fails.
 */
class FillProject implements ShouldQueue
{
    use AttachTask;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = JobBudget::SECONDS;

    /**
     * @param  ?int  $fromId  the original's row, so a project created under its name after a delete is never what is
     *                        copied; null on a job queued before it was recorded
     */
    public function __construct(
        public string $fromUsername,
        public string $toUsername,
        public bool $copyDatabases = true,
        public ?int $fromId = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $this->runTask(function (): void {
            try {
                $result = (new System)->projects()->fillFromProject(
                    $this->fromUsername,
                    $this->toUsername,
                    $this->copyDatabases,
                    fn (string $line) => $this->logTask($line),
                    $this->fromId,
                );
            } catch (Throwable $e) {
                $this->forgetRecordedSource();
                throw $e;
            }

            $this->task()?->mergeDetails([
                'databases_copied' => $result->databasePairs(),
                'warnings' => $result->warnings,
            ]);
        });
    }

    protected function cancelledBeforeWork(): void
    {
        $this->forgetRecordedSource();
    }

    public function failed(?Throwable $e): void
    {
        $task = $this->task();
        if ($task !== null && ! $task->isTerminal()) {
            $this->markFailed($e ?? new RuntimeException('Project fill failed'));
        }

        $system = new System;
        $this->copyVolumesOf($system, $this->fromUsername)?->resumeSourceAfterCopy();
        $this->copyVolumesOf($system, $this->toUsername)?->resumeAfterCopy();
    }

    /** A job killed past its budget never reached the fill's own rollback, so at least neither app stays paused. */
    private function copyVolumesOf(System $system, string $username): ?CopyVolumes
    {
        $user = User::findByUsername($username);
        if ($user === null) {
            return null;
        }

        try {
            return $system->project($user)->copyVolumesForClone();
        } catch (Throwable) {
            return null;
        }
    }

    private function forgetRecordedSource(): void
    {
        $target = User::findByUsername($this->toUsername);
        if ($target !== null) {
            $target->setDetails(['source' => null]);
            $target->save();
        }
    }
}
