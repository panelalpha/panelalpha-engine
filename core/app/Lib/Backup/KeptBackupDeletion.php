<?php

namespace App\Lib\Backup;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Jobs\DeleteBackup;
use App\Models\Backup as BackupRecord;
use App\Models\Task;

/**
 * Deletes a kept backup in the background, as DELETE /projects/{username}/backups/{id} deletes a project's own. The
 * task carries no project: the name it would carry may be another project's by now, whose task list and delete it
 * must not show up in or hold up. The old name is in the task's details.
 */
final class KeptBackupDeletion
{
    /** @throws BackupContainerReadOnlyException */
    public static function queue(BackupRecord $backup): Task
    {
        $backup->loadMissing('container');
        $backup->container?->assertWritable("backup {$backup->id} was not deleted");
        $backup->setDeleteStatus('pending');
        $backup->error = null;
        $backup->save();

        $task = Task::start(
            jobType: DeleteBackup::class,
            queue: 'default',
            username: null,
            details: ['backup_id' => $backup->id, 'action' => 'delete', 'project_username' => $backup->username],
        );
        $backup->recordTask('delete', $task);
        DeleteBackup::dispatch($backup->id)->attachTask($task);

        return $task;
    }
}
