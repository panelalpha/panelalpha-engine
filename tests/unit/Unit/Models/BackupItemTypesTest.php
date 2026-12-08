<?php

namespace Tests\Unit\Models;

use App\Models\BackupItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which items a restore puts back, and the type each is downloaded as. */
class BackupItemTypesTest extends TestCase
{
    #[DataProvider('items')]
    public function test_each_item_type(string $type, string $file, bool $restored, string $contentType): void
    {
        $item = new BackupItem(['remote_path' => 'alice/1/' . $file, 'details' => ['type' => $type]]);

        $this->assertSame($restored, $item->isRestored());
        $this->assertSame($contentType, $item->contentType());
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool, 3: string}> */
    public static function items(): iterable
    {
        yield 'files' => ['files', 'files.tar.gz', true, 'application/gzip'];
        yield 'volume' => ['volume', 'volume-data.tar.gz', true, 'application/gzip'];
        yield 'database' => ['database', 'database-alice_app.sql.gz', true, 'application/gzip'];
        yield 'config' => ['config', 'panelalpha.tar.gz', false, 'application/gzip'];
        yield 'manifest' => ['manifest', 'manifest.json', false, 'application/json'];
    }
}
