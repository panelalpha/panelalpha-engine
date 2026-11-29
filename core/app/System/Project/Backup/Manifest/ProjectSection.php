<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Project\ClassicAppType;
use App\System\Project as UserProject;

final class ProjectSection implements ManifestSection
{
    public function name(): string
    {
        return 'project';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();

        return [
            'username' => $user->username,
            'name' => $user->name,
            'email' => $user->email,
            'runtime' => $project->runsInDind() ? 'container' : 'php_hosting',
            'template' => $user->getTemplate(),
            'app_type' => ClassicAppType::of($user),
            'app_path' => ClassicAppType::installPathOf($user),
            'workload' => $user->getWorkloadSetting(),
            'main_domain' => $user->getMainDomain()?->domain,
            'suspended' => $user->status === 'suspended',
            'protected' => $user->isProtected(),
            'system' => $user->isSystem(),
            'redis' => $user->getRedisConfig(),
            'created_at' => $user->created_at->toIso8601ZuluString(),
        ];
    }
}
