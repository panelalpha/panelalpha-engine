<?php

namespace App\Lib\Backup\Template;

use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * A template read as the completed backup a restore takes: a backup row and its items built from the manifest and
 * never saved, each item at the template's own key with the checksum the manifest lists.
 */
final class TemplateBackup
{
    public const string KIND = 'template';

    public static function record(Template $template): BackupRecord
    {
        $manifest = $template->manifest;
        $record = new BackupRecord;
        $record->id = 0;
        $record->user_id = null;
        $record->username = $manifest->username();
        $record->container_id = $template->location->container->id;
        $record->kind = self::KIND;
        $record->contents = ['files' => true, 'databases' => true];
        $record->setBackupStatus('completed');
        $record->setRelation('container', $template->location->container);
        $record->setRelation('items', new Collection(array_map(
            static fn (array $item, int $index): BackupItem => self::item($template->location, $item, $index + 1),
            $manifest->items(),
            array_keys($manifest->items()),
        )));

        return $record;
    }

    /** @param  array{file: string, type: string, name: string, sha256: string, size_bytes: int, scope?: string, docker_name?: string}  $listed */
    private static function item(TemplateLocation $location, array $listed, int $id): BackupItem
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
