<?php

namespace App\Lib\Backup\Stored;

use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * A backup in a store read as the completed backup a restore takes: a backup row and its items built from the manifest
 * and never saved, each item at its own key in the folder with the checksum the manifest lists. A row another engine, or
 * this one, keeps of the same backup is neither read nor written.
 */
final class StoredRecord
{
    public static function record(StoredBackup $stored): BackupRecord
    {
        $manifest = $stored->manifest;
        $record = new BackupRecord;
        $record->id = 0;
        $record->user_id = null;
        $record->username = $manifest->username();
        $record->container_id = $stored->location->container->id;
        $record->kind = $manifest->kind();
        $record->contents = $manifest->contents();
        $record->setBackupStatus('completed');
        $record->setRelation('container', $stored->location->container);
        $record->setRelation('items', new Collection(array_map(
            static fn (array $item, int $index): BackupItem => self::item($stored->location, $item, $index + 1),
            $manifest->items(),
            array_keys($manifest->items()),
        )));

        return $record;
    }

    /** @param  array{file: string, type: string, name: string, sha256: string, size_bytes: int, scope?: string, docker_name?: string}  $listed */
    private static function item(StoredLocation $location, array $listed, int $id): BackupItem
    {
        $item = new BackupItem;
        $item->id = $id;
        $item->backup_id = 0;
        $item->remote_path = $location->key($listed['file']);
        $item->size_bytes = $listed['size_bytes'];
        $item->details = array_diff_key($listed, ['file' => true, 'size_bytes' => true]);

        return $item;
    }
}
