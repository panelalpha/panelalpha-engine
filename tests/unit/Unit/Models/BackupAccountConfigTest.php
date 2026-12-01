<?php

namespace Tests\Unit\Models;

use App\Models\Backup;
use App\Models\BackupItem;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a backup says about the container's ~/.panelalpha: whether it holds it, and whether it could have. */
class BackupAccountConfigTest extends TestCase
{
    /** @param  list<string>  $types */
    #[DataProvider('backups')]
    public function test_a_backup_names_its_account_config(array $types, bool $holds, bool $predates): void
    {
        $backup = $this->backupHolding($types);

        $this->assertSame($holds, $backup->accountConfigItem() !== null);
        $this->assertSame($predates, $backup->predatesAccountConfig());
    }

    /** @return iterable<string, array{0: list<string>, 1: bool, 2: bool}> */
    public static function backups(): iterable
    {
        yield 'a container with ~/.panelalpha' => [['files', 'config', 'volume', 'manifest'], true, false];
        yield 'a container without ~/.panelalpha' => [['files', 'volume', 'manifest'], false, false];
        yield 'databases only' => [['database', 'manifest'], false, false];
        yield 'taken before backups held it' => [['files', 'volume', 'database'], false, true];
    }

    public function test_the_item_is_the_one_holding_the_directory(): void
    {
        $item = $this->backupHolding(['files', 'config', 'manifest'])->accountConfigItem();

        $this->assertSame('alice/1/config', $item?->remote_path);
    }

    public function test_the_manifest_is_the_item_of_its_type_and_none_for_a_backup_taken_before_it(): void
    {
        $this->assertSame('alice/1/manifest', $this->backupHolding(['files', 'config', 'manifest'])->manifestItem()?->remote_path);
        $this->assertNull($this->backupHolding(['files', 'volume', 'database'])->manifestItem());
    }

    /** @param  list<string>  $types */
    private function backupHolding(array $types): Backup
    {
        $backup = new Backup;
        $backup->setRelation('items', new Collection(array_map(
            static fn (string $type): BackupItem => new BackupItem(['remote_path' => 'alice/1/'.$type, 'details' => ['type' => $type]]),
            $types,
        )));

        return $backup;
    }
}
