<?php

namespace App\System\Project\Backup\Manifest;

use App\System\Project as UserProject;

/** The project's cron jobs; a job's hash depends on its crontab line, so it is left out. */
final class CronSection implements ManifestSection
{
    public function name(): string
    {
        return 'cron_jobs';
    }

    public function describe(UserProject $project): array
    {
        return array_map(
            static fn (array $job): array => array_diff_key($job, ['hash' => true]),
            $project->cron()->list(),
        );
    }
}
