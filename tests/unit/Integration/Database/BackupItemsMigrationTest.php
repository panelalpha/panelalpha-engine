<?php

namespace Tests\Integration\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** backup_items is unique per backup and remote path, on SQLite and within MySQL's 3072-byte key limit. */
class BackupItemsMigrationTest extends TestCase
{
    use InMemoryDatabase;

    private const MIGRATION = 'database/migrations/2026_09_04_120002_create_backup_items_table.php';

    private const MYSQL_KEY_BYTES = 3072;

    public function test_on_mysql_the_unique_index_fits_the_key_limit(): void
    {
        $queries = $this->queriesOn('mysql');
        $unique = array_values(array_filter($queries, static fn (string $q): bool => str_contains($q, 'add unique') || str_contains($q, 'ADD UNIQUE')));

        $this->assertCount(1, $unique, implode("\n", $queries));
        $this->assertSame(1, preg_match('/\(backup_id, remote_path\((\d+)\)\)/', $unique[0], $m), $unique[0]);
        $this->assertLessThanOrEqual(self::MYSQL_KEY_BYTES, 8 + 4 * (int) $m[1]);
    }

    public function test_on_sqlite_the_unique_index_covers_the_backup_and_the_path(): void
    {
        $this->bootInMemoryDatabase();

        $this->assertContains(
            'backup_items_backup_id_remote_path_unique',
            array_column(Schema::getIndexes('backup_items'), 'name'),
        );
    }

    /** @return list<string> */
    private function queriesOn(string $connection): array
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);
        try {
            $logged = DB::connection($connection)->pretend(fn () => (require base_path(self::MIGRATION))->up());
        } finally {
            DB::setDefaultConnection($default);
        }

        return array_map(static fn (array $entry): string => (string) $entry['query'], $logged);
    }
}
