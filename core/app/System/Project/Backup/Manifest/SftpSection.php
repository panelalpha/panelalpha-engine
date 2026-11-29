<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\SftpAccount;
use App\System\Project as UserProject;

/** SFTP logins: the stored password is a crypt hash, the key a public one. */
final class SftpSection implements ManifestSection
{
    public function name(): string
    {
        return 'sftp_accounts';
    }

    public function describe(UserProject $project): array
    {
        return SftpAccount::query()->where('user_id', $project->model()->id)->orderBy('id')->get()
            ->map(static fn (SftpAccount $account): array => [
                'username' => $account->username,
                'auth_method' => $account->auth_method,
                'password_hash' => $account->password,
                'public_key' => $account->public_key,
                'details' => $account->details ?? [],
            ])
            ->values()
            ->all();
    }
}
