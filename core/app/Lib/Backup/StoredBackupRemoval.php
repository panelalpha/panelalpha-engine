<?php

namespace App\Lib\Backup;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Integrations\Storage\BackupStorage;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\System\Project\Backup\BackupTransfer;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Deletes one backup: its objects from its store, then its row. It needs the row and its store only, never the
 * project, so a backup whose project was deleted goes the same way as any other. Everything under the backup's own
 * prefix goes in one call, and an object recorded outside it (a store whose prefix changed since) by its path.
 *
 * A store that refuses keeps the row, marked failed with the reason, so the delete can be asked again. A read-only store
 * is not asked: the delete is refused and the row stays as it was.
 */
class StoredBackupRemoval
{
    /** @var Closure(BackupContainer): BackupStorage */
    private Closure $storage;

    /** @param  null|callable(BackupContainer): BackupStorage  $storage  the store's storage; the container's own by default */
    public function __construct(?callable $storage = null)
    {
        $this->storage = $storage !== null
            ? Closure::fromCallable($storage)
            : static fn (BackupContainer $container): BackupStorage => $container->storage();
    }

    /** @throws BackupContainerReadOnlyException with the row left as it was */
    public function remove(BackupRecord $record): void
    {
        $container = self::containerOf($record);
        $container->assertWritable("backup {$record->id} was not deleted");
        $storage = ($this->storage)($container);
        $record->saveDeleteStatus('running');

        try {
            $prefix = BackupTransfer::prefix($container, $record->username, $record->id);
            $storage->deletePrefix($prefix);
            $this->deleteOutside($storage, $record, $prefix);
        } catch (Throwable $e) {
            $record->saveDeleteStatus('failed', $e->getMessage());

            return;
        }

        $record->delete();
    }

    /**
     * remove() for a caller that has to stop when the backup is still there.
     *
     * @throws RuntimeException with the reason the store gave
     */
    public function removeOrFail(BackupRecord $record): void
    {
        $id = $record->id;
        $this->remove($record);

        $left = BackupRecord::query()->find($id);
        if ($left !== null) {
            throw new RuntimeException($left->error ?? "Failed to delete backup {$id}");
        }
    }

    private static function containerOf(BackupRecord $record): BackupContainer
    {
        $record->loadMissing('container');
        $container = $record->container;
        if ($container === null) {
            throw new RuntimeException('Backup container not found for record '.$record->id);
        }

        return $container;
    }

    private function deleteOutside(BackupStorage $storage, BackupRecord $record, string $prefix): void
    {
        $record->loadMissing('items');
        foreach ($record->items as $item) {
            $path = (string) $item->remote_path;
            if ($path === '' || str_starts_with($path, $prefix)) {
                continue;
            }

            $storage->delete($path);
            if ($storage->exists($path)) {
                throw new RuntimeException("Could not remove backup object {$path}");
            }
        }
    }
}
