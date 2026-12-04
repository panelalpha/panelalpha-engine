<?php

namespace App\Console\Commands\Usage;

use App\Http\Requests\MetricsRangeRequest;
use App\Lib\Host\MetricBuckets;
use App\Lib\Host\ProjectStats;

class ProjectMetricsHistoryCommand extends UsageCommand
{
    protected $signature = 'project:metrics:history
                            {project : Project username}
                            {--range=24h : 1h, 24h, 7d or 30d}';

    protected $description = 'Show a project\'s CPU, memory and disk use over a range';

    public function handle(): int
    {
        $range = $this->validated(['range' => $this->option('range')], (new MetricsRangeRequest)->rules());
        $user = $this->project();

        return $this->printJson(ProjectStats::history($user->username, $range['range'] ?? MetricBuckets::DEFAULT_RANGE));
    }
}
