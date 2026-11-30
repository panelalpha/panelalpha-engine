<?php

namespace App\Console\Commands\Usage;

use App\Lib\Usage\ProjectTraffic;
use Illuminate\Console\Command;

/** Hourly: each project's transfer and visitors this calendar month, as the project resource shows them. */
class SampleProjectTrafficCommand extends Command
{
    protected $signature = 'metrics:projects:traffic';

    protected $description = 'Record every project\'s transfer and visitors this calendar month';

    public function handle(ProjectTraffic $traffic): int
    {
        $measured = $traffic->sample();

        if ($this->getOutput()->isVerbose()) {
            $this->line("{$measured} project(s).");
        }

        return self::SUCCESS;
    }
}
