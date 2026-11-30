<?php

namespace App\Console\Commands\Backup\Kept;

use App\Exceptions\NotFoundException;
use App\Models\Backup as BackupRecord;

/** The kept backup a command names by id; a backup that still has a project is not one. */
trait KeptBackupLookup
{
    private function keptOrFail(string $id): BackupRecord
    {
        $backup = ctype_digit($id)
            ? BackupRecord::query()->kept()->with(['container', 'items'])->find((int) $id)
            : null;

        return $backup ?? throw new NotFoundException("Kept backup '{$id}' not found.", BackupRecord::class);
    }

    private static function size(BackupRecord $backup): string
    {
        $bytes = (int) $backup->items->sum('size_bytes');
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / (1024 * 1024), 1).' MB';
    }
}
