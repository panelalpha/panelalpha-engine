<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Project\Create\ProjectSourceView;
use App\Models\User;
use App\System\Project as UserProject;

/**
 * What the last deploy settled on and where the source comes from. Credentials for other services stay out: only
 * their names are listed, for setting them again.
 */
final class DeploySection implements ManifestSection
{
    private const array SERVICE_CREDENTIALS = ['git_token', 'git_deploy_key', 'cloudflare_api_token', 'cloudflare_tunnel_token', 'registry_auth'];

    public function name(): string
    {
        return 'deploy';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();
        $details = $user->getDetails();

        return [
            'snapshot' => User::copiedDeploySnapshot($details),
            'source' => ProjectSourceView::of($user),
            'credentials_not_included' => $this->presentCredentials($details),
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return list<string>
     */
    private function presentCredentials(array $details): array
    {
        return array_values(array_filter(
            self::SERVICE_CREDENTIALS,
            static fn (string $key): bool => ! empty($details[$key]),
        ));
    }
}
