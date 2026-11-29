<?php

namespace App\System\Project\Backup\Manifest;

use App\System\Project as UserProject;

/** A classic account's own php.ini directives per PHP version and its pool settings; a domain's .user.ini is in its home. */
final class PhpSection implements ManifestSection
{
    public function name(): string
    {
        return 'php';
    }

    public function describe(UserProject $project): array
    {
        if ($project->runsInDind()) {
            return [];
        }
        $user = $project->model();

        return [
            'account_directives' => $this->accountDirectives($project),
            'fpm_pool' => $user->getPhpFpmPoolSettings(),
            'lsphp' => $user->getLsPhpSettings(),
        ];
    }

    /** @return array<string, array<array-key, mixed>> */
    private function accountDirectives(UserProject $project): array
    {
        $directives = [];
        foreach ($project->system()->php()->listAvailablePhpVersions() as $version) {
            $settings = $project->php()->getCustomIniSettings((string) $version);
            if ($settings !== []) {
                $directives[(string) $version] = $settings;
            }
        }

        return $directives;
    }
}
