<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Stored\ProjectBackupLocation;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Backup\Stored\StoredRecord;
use App\Models\BackupContainer;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/** A backup found in a store: what its folder holds against its manifest, and whether a project can be made from it. */
class StoredBackupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
    }

    public function test_a_whole_backup_with_every_item_can_be_restored(): void
    {
        $stored = self::stored(StoredManifestFixture::backup());

        $this->assertNull($stored->refusal());
        $this->assertSame([], $stored->missing());
        $this->assertSame("Backup 12 of 'shop'", $stored->name());
        $this->assertSame(['project' => 'shop', 'backup' => 12, 'created_at' => '2026-11-30T12:00:00Z', 'kind' => 'manual',
            'contents' => ['files' => true, 'databases' => true], 'size_bytes' => 185, 'runtime' => 'container', 'encryption' => null], $stored->summary());
    }

    public function test_an_item_missing_or_at_another_size_refuses_it(): void
    {
        $stored = self::stored(StoredManifestFixture::backup(), ['files.tar.gz' => 99, 'volume-db_data.tar.gz' => null]);

        $this->assertSame('backup_items_missing', $stored->refusal()['code'] ?? null);
        $this->assertSame(['files.tar.gz', 'volume-db_data.tar.gz'], $stored->missing());
        $this->assertStringContainsString('files.tar.gz, volume-db_data.tar.gz', $stored->refusal()['message'] ?? '');
    }

    public function test_the_files_or_the_databases_alone_make_no_project(): void
    {
        $databases = self::stored(StoredManifestFixture::backup([
            'backup' => ['contents' => ['files' => false, 'databases' => true]],
            'items' => [StoredManifestFixture::item('database-shop_app.sql.gz', 'database', 'shop_app', 20)],
        ]));
        $files = self::stored(StoredManifestFixture::backup([
            'backup' => ['contents' => ['files' => true, 'databases' => false]],
            'items' => [StoredManifestFixture::item('files.tar.gz', 'files', 'files', 100)],
        ]));

        $this->assertSame(['backup_not_whole', 'backup_not_whole'], [$databases->refusal()['code'] ?? null, $files->refusal()['code'] ?? null]);
    }

    public function test_a_section_a_restore_reads_must_have_been_described(): void
    {
        $needed = self::stored(StoredManifestFixture::backup(['incomplete' => [['section' => 'environment', 'error' => 'x'], ['section' => 'ftp', 'error' => 'y']]]));
        $spare = self::stored(StoredManifestFixture::backup(['incomplete' => [['section' => 'ftp', 'error' => 'y'], ['section' => 'limits', 'error' => 'z']]]));

        $this->assertSame('manifest_incomplete', $needed->refusal()['code'] ?? null);
        $this->assertStringContainsString('environment', $needed->refusal()['message'] ?? '');
        $this->assertStringNotContainsString('ftp', $needed->refusal()['message'] ?? '');
        $this->assertNull($spare->refusal());
    }

    public function test_it_is_restored_through_a_record_that_is_never_saved(): void
    {
        $record = StoredRecord::record(self::stored(StoredManifestFixture::backup(['backup' => ['kind' => 'scheduled']])));

        $this->assertFalse($record->exists);
        $this->assertSame(['shop', 'scheduled', 'completed'], [$record->username, $record->kind, $record->backupStatus()]);
        $this->assertSame('engines/shop/12/files.tar.gz', $record->items[0]->remote_path);
        $this->assertSame(StoredManifestFixture::SHA, $record->items[0]->details['sha256']);
        $this->assertCount(5, $record->items);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, int|null>  $sizes  an item's size in the folder, null for one that is not there
     */
    private static function stored(array $document, array $sizes = []): StoredBackup
    {
        $container = new BackupContainer;
        $container->id = 7;
        $container->credentials = ['prefix' => 'engines'];
        $manifest = StoredManifest::parse(StoredManifestFixture::json($document));
        $objects = array_filter(
            [...array_column($manifest->items(), 'size_bytes', 'file'), ...$sizes],
            static fn (?int $size): bool => $size !== null,
        );

        return new StoredBackup(new ProjectBackupLocation($container, $manifest->username(), (int) $manifest->backupId()), $manifest, $objects);
    }
}
