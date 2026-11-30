<?php

namespace App\Http\Resources;

use App\Lib\Backup\KeptBackupRetention;
use App\Models\Backup as BackupRecord;

/** A backup kept from a deleted project: the backup resource with what its project was. */
class KeptBackupResource extends BackupResource
{
    public function toArray($request)
    {
        $backup = $this->resource;
        assert($backup instanceof BackupRecord);

        return [
            ...parent::toArray($request),
            'project_username' => $backup->username,
            'project_deleted_at' => $backup->project_deleted_at?->toIso8601String(),
            'project_kind' => $backup->project_kind,
            'expires_at' => KeptBackupRetention::expiresAt($backup->project_deleted_at)?->toIso8601String(),
        ];
    }
}
