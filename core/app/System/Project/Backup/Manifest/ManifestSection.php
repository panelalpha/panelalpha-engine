<?php

namespace App\System\Project\Backup\Manifest;

use App\System\Project as UserProject;

/** One part of a backup's manifest: what another Engine needs to set that part of the project up again. */
interface ManifestSection
{
    public function name(): string;

    /** @return array<array-key, mixed> */
    public function describe(UserProject $project): array;
}
