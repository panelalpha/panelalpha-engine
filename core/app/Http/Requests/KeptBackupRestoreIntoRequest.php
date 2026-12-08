<?php

namespace App\Http\Requests;

use App\Lib\Project\Create\CreateShape;
use App\Models\Backup as BackupRecord;

/** The body {@see BackupRestoreIntoRequest} takes, its limits checked as the deleted project's kind takes them. */
class KeptBackupRestoreIntoRequest extends BackupRestoreIntoRequest
{
    /** A backup that is not a kept one is answered with 404 by the controller. */
    protected function restoresContainer(): bool
    {
        $id = $this->route('id');
        $backup = is_string($id) && ctype_digit($id) && strlen($id) <= 18 ? BackupRecord::query()->kept()->find((int) $id) : null;

        return $backup === null || $backup->project_kind === CreateShape::RUNTIME_CONTAINER;
    }
}
