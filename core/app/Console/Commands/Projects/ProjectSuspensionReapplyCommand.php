<?php

namespace App\Console\Commands\Projects;

use App\Lib\Project\ProjectSuspension;
use Illuminate\Console\Command;

class ProjectSuspensionReapplyCommand extends Command
{
    protected $signature = 'project:suspension:reapply
                            {--older-than=120 : Leave a suspend or unsuspend started this many seconds ago to its request}';

    protected $description = 'Apply again a suspend or unsuspend whose process died after it saved the status (restart, OOM kill)';

    public function handle(): int
    {
        $done = app(ProjectSuspension::class)->reapplyInterrupted(max(0, (int) $this->option('older-than')));
        $this->info('Applied again '.count($done).' interrupted suspend(s) or unsuspend(s).'.($done === [] ? '' : ' projects: '.implode(', ', $done)));

        return 0;
    }
}
