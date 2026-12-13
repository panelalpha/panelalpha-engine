<?php

namespace App\System\Project\Deployment;

use App\Models\User as ModelsUser;

/**
 * A create refused because the host already held its name: it made no account, so the project is not kept without
 * one, and only its records go. What holds the name is left as it is; it is not this project's to remove.
 */
final class ForgetProject implements FailureDisposition
{
    public function afterCancelled(ModelsUser $user, string $message): void
    {
        $this->forget($user);
    }

    public function afterFailure(ModelsUser $user, string $message): void
    {
        $this->forget($user);
    }

    /** The records' delete takes the deploy log with it, so a cancel needs the tail kept as much as a failure. */
    public function hookRunsOnCancel(): bool
    {
        return true;
    }

    public function hookName(): string
    {
        return 'rollback';
    }

    /** Re-read by id, as {@see RollBackProject} does: a newer project may have taken the name since. */
    private function forget(ModelsUser $user): void
    {
        $fresh = $user->getKey() === null ? null : ModelsUser::query()->whereKey($user->getKey())->first();
        $fresh?->project()->forgetRecords();
    }
}
