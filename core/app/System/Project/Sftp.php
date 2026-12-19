<?php

namespace App\System\Project;

use App\Models\User as ModelsUser;
use App\System\Project as ProjectAggregate;
use App\System\Services\Sftp as HostSftp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Project SFTP collaborator — login lines for this Project and host-wide rebuild.
 */
class Sftp
{
    public function __construct(
        private readonly ProjectAggregate $project,
    ) {}

    public function loginLines(): string
    {
        $osUser = $this->project->syncLinuxUser();
        $home = $this->project->homeDirPath();
        $config = '';
        $allowed = FileLogins::allowed($this->project->model());
        foreach ($this->project->model()->getSftpAccounts() as $acc) {
            $config .= HostSftp::loginLine($acc, $osUser, $home, $allowed);
        }

        return $config;
    }

    public function rebuild(): void
    {
        $this->project->system()->sftp()->holdingLogins(fn () => $this->rebuildNow());
    }

    private function rebuildNow(): void
    {
        $config = '';
        foreach ($this->usersWithSftpAccounts() as $user) {
            /** @var ModelsUser $user */
            try {
                $project = $this->project->system()->project($user);
                $config .= $project->sftp()->loginLines();
            } catch (\Exception $e) {
                Log::warning('Could not rebuild SFTP accounts for user '.$user->username, [
                    'exception' => $e,
                ]);
            }
        }

        $this->project->system()->sftp()->applyLogins($config);
    }

    /**
     * @return Collection<int, ModelsUser>
     */
    protected function usersWithSftpAccounts(): Collection
    {
        return ModelsUser::with('sftpAccounts')
            ->whereHas('sftpAccounts')
            ->get();
    }
}
