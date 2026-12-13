<?php

namespace App\Lib\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\System\Project\Backup;
use App\System\Project\Backup\BackupTransfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Removes what a failed backup uploaded when its own cleanup could not (a store that went read-only or away mid-run),
 * since a failed backup is in no list and nothing else would remove it. backup:failed:clean runs this hourly for every
 * backup {@see Backup} marked so.
 */
class FailedBackupCleanup
{
    /** @return Builder<BackupRecord> */
    public static function due(): Builder
    {
        return BackupRecord::query()->where('async_status->cleanup', BackupRecord::CLEANUP_PENDING);
    }

    /**
     * The backup's objects go, then its mark and the cleanup failure in its error.
     *
     * @throws \Throwable the store's refusal; the backup stays marked for the next run
     */
    public function clean(BackupRecord $backup): void
    {
        $container = $backup->container;
        if ($container !== null) {
            $this->storage($container)->deletePrefix(BackupTransfer::prefix($container, $backup->username, $backup->id));
        }
        BackupItem::query()->where('backup_id', $backup->id)->delete();

        $backup->setCleanupStatus(null);
        $backup->error = $backup->error === null ? null : Str::before($backup->error, Backup::CLEANUP_FAILED);
        $backup->save();
    }

    protected function storage(BackupContainer $container): BackupStorage
    {
        return $container->storage();
    }
}
