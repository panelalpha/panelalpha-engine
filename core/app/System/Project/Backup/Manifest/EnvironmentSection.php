<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\User;
use App\System\Project as UserProject;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\Strategy\AccountSecrets;

/**
 * A container project's env vars, the app login and database password its restored data was made with, and the salt
 * its generated secrets were derived with.
 */
final class EnvironmentSection implements ManifestSection
{
    public function name(): string
    {
        return 'environment';
    }

    public function describe(UserProject $project): array
    {
        if (! $project->runsInDind()) {
            return [];
        }
        $user = $project->model();
        $details = $user->getDetails();

        return [
            ...User::copiedEnvDetails($details),
            'app_credentials' => $user->getAppCredentials(),
            'app_database_password' => $details[AppDatabase::PASSWORD_DETAIL] ?? null,
            AccountSecrets::SALT_DETAIL => AccountSecrets::saltIn($details),
        ];
    }
}
