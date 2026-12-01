<?php

namespace App\System\Project\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Support\JobDeadline;
use App\System\Project as UserProject;
use Closure;

/** The ~/.panelalpha a container backup holds, put into a new project's account: a backup restore leaves it out. */
final readonly class AccountConfigRestore
{
    private const string STAGING = 'account-config';

    /** @param  (Closure(BackupItem, string): void)|null  $checkStaged  refuses the item downloaded to the path given */
    public function __construct(
        private UserProject $target,
        private BackupRecord $record,
        private ?Closure $checkStaged = null,
        private bool $keepAside = false,
    ) {}

    /** @return bool false when the backup holds no account config */
    public function restore(BackupStorage $storage): bool
    {
        $item = $this->record->accountConfigItem();
        if ($item === null) {
            return false;
        }
        $deadline = JobDeadline::startingNow();
        $staging = new StagingDirectory($this->target);
        $stagingDir = $staging->path($this->target->username(), self::STAGING);
        $staging->ensure($stagingDir);
        try {
            $path = (new BackupTransfer($this->record, $deadline))->download(collect([$item]), $storage, $stagingDir)[$item->id];
            if ($this->checkStaged !== null) {
                ($this->checkStaged)($item, $path);
            }
            $content = ProjectContent::of($this->target, $deadline);
            $content->config->restore($path, $content->files, $this->keepAside);
        } finally {
            $staging->clean($stagingDir);
        }

        return true;
    }
}
