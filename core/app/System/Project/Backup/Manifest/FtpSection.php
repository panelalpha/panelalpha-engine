<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\FtpAccount;
use App\System\Project as UserProject;

/** FTP logins with the password hash pure-ftpd keeps for each. */
final class FtpSection implements ManifestSection
{
    public function name(): string
    {
        return 'ftp_accounts';
    }

    public function describe(UserProject $project): array
    {
        $ftp = $project->system()->ftp();

        return FtpAccount::query()->where('user_id', $project->model()->id)->orderBy('id')->get()
            ->map(static fn (FtpAccount $account): array => [
                'user' => $account->user,
                'directory' => $account->directory,
                'details' => $account->details ?? [],
                'password_hash' => $ftp->passwordHash($account->user),
            ])
            ->values()
            ->all();
    }
}
