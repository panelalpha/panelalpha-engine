<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Limits\ResourceLimit;
use App\System\Project as UserProject;

/** Each limit as the project stores it: null is unset, -1 unlimited. */
final class LimitsSection implements ManifestSection
{
    public function name(): string
    {
        return 'limits';
    }

    public function describe(UserProject $project): array
    {
        $limits = [];
        foreach (ResourceLimit::all() as $limit) {
            $limits[$limit->key] = $project->model()->limit($limit);
        }

        return $limits;
    }
}
