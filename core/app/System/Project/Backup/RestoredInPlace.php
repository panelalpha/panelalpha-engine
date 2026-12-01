<?php

namespace App\System\Project\Backup;

use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Backup\Stored\StoredProject;
use App\System\Project as UserProject;
use App\System\Project\Dind\CopiedFrom;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The files a restore put back into the container project they were backed up from, made to agree with what the engine
 * holds of the project now. A restore changes neither the project's record nor its database users, so where the files
 * name the application database password, the address or the Engine API token the project had when it was backed up,
 * or the login a recipe was given then, they get the ones it has now: the engine's record wins.
 */
final readonly class RestoredInPlace
{
    public function __construct(private UserProject $project) {}

    /** @param  ?string  $manifestPath  the backup's manifest as downloaded; without one that can be read only the login is written again */
    public function agreeWithRecord(?string $manifestPath): void
    {
        $backedUp = $manifestPath === null ? null : $this->projectAsBackedUp($manifestPath);
        if ($backedUp !== null) {
            $this->project->repointRunFileCopiedFrom($backedUp);
            $this->project->repointAppFilesCopiedFrom($backedUp);
        }
        $this->project->deliverStoredAppCredentials();
    }

    /** Null, with the reason logged, for a manifest this engine cannot read or whose secret values it cannot open. */
    private function projectAsBackedUp(string $manifestPath): ?CopiedFrom
    {
        try {
            $manifest = StoredManifest::parse((string) file_get_contents($manifestPath), new ManifestKeyring);
        } catch (Throwable $e) {
            return $this->unread($e->getMessage());
        }
        if ($manifest->missingKey() !== null) {
            return $this->unread('its secret values are sealed with a backup key this engine does not hold');
        }

        return new StoredProject($manifest);
    }

    private function unread(string $reason): null
    {
        Log::warning("The restored files of '{$this->project->username()}' were not compared with the project as it was backed up: {$reason}");

        return null;
    }
}
