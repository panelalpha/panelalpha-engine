<?php

namespace Tests\Integration\Backup;

use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\StoredBackupRemoval;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use RuntimeException;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Deleting a backup needs its row and its store, never its project: the prefix goes in one call, an object recorded
 * outside it by its own path, and a store that refuses keeps the row.
 */
class StoredBackupRemovalTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
    }

    public function test_a_backup_without_a_project_is_removed_with_its_objects(): void
    {
        $record = $this->keptBackup();
        $storage = new FakeStorage;
        $storage->objects = ["shop/{$record->id}/home.tar.gz" => 'a', 'shop/elsewhere/database-shop_app.sql.gz' => 'b', 'blog/9/home.tar.gz' => 'c'];
        $this->pathsOf($record, ["shop/{$record->id}/home.tar.gz", 'shop/elsewhere/database-shop_app.sql.gz']);

        $this->removal($storage)->removeOrFail($record);

        $this->assertNull(BackupRecord::query()->find($record->id));
        $this->assertSame(["shop/{$record->id}/"], $storage->deletePrefixCalls);
        $this->assertSame(['blog/9/home.tar.gz'], array_keys($storage->objects), 'only what the backup recorded goes');
    }

    public function test_a_store_that_refuses_keeps_the_row_with_the_reason(): void
    {
        $record = $this->keptBackup();
        $storage = new FakeStorage(deletePrefixFailureMessage: 'bucket unreachable');

        try {
            $this->removal($storage)->removeOrFail($record);
            $this->fail('The delete was reported as done.');
        } catch (RuntimeException $e) {
            $this->assertSame('bucket unreachable', $e->getMessage());
        }

        $row = BackupRecord::query()->find($record->id);
        $this->assertSame('failed', $row?->deleteStatus());
        $this->assertSame('bucket unreachable', $row->error);
    }

    private function removal(BackupStorage $storage): StoredBackupRemoval
    {
        return new StoredBackupRemoval(static fn (BackupContainer $container): BackupStorage => $storage);
    }

    private function keptBackup(): BackupRecord
    {
        $container = BackupContainer::query()->create(['name' => 'disk', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/disk', 'credentials' => null]);
        $record = BackupRecord::query()->forceCreate([
            'user_id' => null,
            'username' => 'shop',
            'container_id' => $container->id,
            'async_status' => ['backup' => 'completed'],
            'project_deleted_at' => now(),
        ]);

        return $record;
    }

    /** @param list<string> $paths */
    private function pathsOf(BackupRecord $record, array $paths): void
    {
        foreach ($paths as $path) {
            BackupItem::query()->create(['backup_id' => $record->id, 'remote_path' => $path, 'size_bytes' => 1, 'details' => ['type' => 'files']]);
        }
    }
}
