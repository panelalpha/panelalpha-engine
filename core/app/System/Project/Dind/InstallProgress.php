<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Platform\PlatformStage;
use App\System\Project\Dind as DindProject;

/**
 * How far the install commands of a project's first deploy got. A deploy whose app never answered is stored as
 * partial whether its install failed or not, so for one of those the app's own boot log says.
 */
final class InstallProgress
{
    private const LOG_LINES = 1000;

    /** What the boot script announces before each command. */
    private const STEP = '/^\[panelalpha\] ('.PlatformStage::INSTALL.'|'.PlatformStage::UPGRADE.'|'.PlatformStage::START.'): /m';

    public function __construct(private readonly DindProject $project) {}

    /** Null when a partial deploy has no app container left to tell. */
    public function finished(): ?bool
    {
        $model = $this->project->userModel();
        if (! $model->deploysAsUpgrade()) {
            return false;
        }
        if ($model->hasDeployedBefore() || $model->getDeploymentStatus() === 'success') {
            return true;
        }

        return $this->finishedInContainer();
    }

    /** A daemon that cannot say counts as finished: installing over data loses it. */
    private function finishedInContainer(): ?bool
    {
        try {
            $daemon = $this->project->accountDaemon();
            $containers = $daemon->stackContainerIds(stopped: true, service: GeneratedCompose::APP_SERVICE);
            if ($containers === []) {
                return null;
            }

            return preg_match_all(self::STEP, $daemon->logTail($containers[0], self::LOG_LINES), $steps) < 1
                || end($steps[1]) !== PlatformStage::INSTALL;
        } catch (\Throwable) {
            return true;
        }
    }
}
