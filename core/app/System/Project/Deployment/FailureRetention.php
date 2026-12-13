<?php

namespace App\System\Project\Deployment;

use App\Lib\Deploy\Platform\PlatformStage;
use App\Models\User as ModelsUser;
use Illuminate\Support\Facades\Log;

/**
 * A failed Deploy keeps the Project; only explicit Delete tears it down.
 */
final class FailureRetention
{
    public static function retainAfterDeployFailure(ModelsUser $user, string $message): void
    {
        try {
            $user->setDetails(self::failedDetails($user, $message));
            $user->save();
        } catch (\Throwable $e) {
            Log::warning(
                "Failed to persist deploy failure state for {$user->username}: {$e->getMessage()}",
            );
        }
    }

    /**
     * A failed redeploy does not undo the install: the flag keeps the next
     * deploy in the upgrade phase ({@see PlatformStage::phaseFor()}).
     *
     * @return array<string, mixed>
     */
    private static function failedDetails(ModelsUser $user, string $message): array
    {
        $details = ['error' => $message, 'deployment_status' => 'failed'];
        if (self::lastDeployServed($user)) {
            $details['deployed_before'] = true;
        }

        return $details;
    }

    /** A cancelled redeploy leaves the version that served before it, so the status it had stands. */
    public static function retainAfterDeployCancelled(ModelsUser $user, string $message): void
    {
        self::retainUnlessServing($user, $message, 'cancellation');
    }

    /**
     * A refused archive replaced nothing: a project that served keeps its status, while one whose first deploy it was
     * has never had a site and is recorded failed, as a corrupt archive is.
     */
    public static function retainAfterArchiveRefused(ModelsUser $user, string $message): void
    {
        self::retainUnlessServing($user, $message, 'archive refusal');
    }

    private static function retainUnlessServing(ModelsUser $user, string $message, string $what): void
    {
        if (self::lastDeployServed($user) || $user->hasDeployedBefore()) {
            return;
        }
        try {
            $user->setDetails(self::failedDetails($user, $message));
            $user->save();
        } catch (\Throwable $e) {
            Log::warning(
                "Failed to persist deploy {$what} state for {$user->username}: {$e->getMessage()}",
            );
        }
    }

    private static function lastDeployServed(ModelsUser $user): bool
    {
        return in_array($user->getDeploymentStatus(), ['success', 'partial'], true);
    }
}
