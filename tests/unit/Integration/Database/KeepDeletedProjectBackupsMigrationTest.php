<?php

namespace Tests\Integration\Database;

use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A backup may outlive its project: `user_id` is nullable, the backup of a project still in the database still goes
 * with it, and a rollback would orphan nothing it cannot put back.
 */
class KeepDeletedProjectBackupsMigrationTest extends TestCase
{
    use InMemoryDatabase;

    private const MIGRATION = 'database/migrations/2026_11_30_100000_keep_deleted_project_backups.php';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    public function test_on_sqlite_a_backup_can_lose_its_project_and_an_attached_one_still_goes_with_it(): void
    {
        $this->bootInMemoryDatabase();

        $this->assertTrue(Schema::hasColumns('backups', ['project_deleted_at', 'project_kind', 'mysql_prefix', 'deleted_project', 'mysql_password_hashes']));
        $this->assertContains('backups_project_deleted_at_index', array_column(Schema::getIndexes('backups'), 'name'));

        $alice = $this->makeUser('alice');
        $attached = $this->backup($alice->id, 'alice');
        $kept = $this->backup(null, 'bob', now());
        $alice->delete();

        $this->assertNull(BackupRecord::query()->find($attached->id), 'the cascade still takes a project\'s own backups');
        $this->assertNotNull(BackupRecord::query()->find($kept->id));
    }

    public function test_a_rollback_is_refused_while_backups_of_deleted_projects_are_kept(): void
    {
        $this->bootInMemoryDatabase();
        $kept = $this->backup(null, 'bob', now());

        try {
            (require base_path(self::MIGRATION))->down();
            $this->fail('The rollback went ahead with a kept backup.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 backup(s) of deleted projects are kept', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('backups', 'deleted_project'));
        $this->assertNotNull(BackupRecord::query()->find($kept->id));
    }

    public function test_without_kept_backups_the_rollback_restores_the_column_and_its_cascade(): void
    {
        $this->bootInMemoryDatabase();

        (require base_path(self::MIGRATION))->down();

        $this->assertFalse(Schema::hasColumn('backups', 'deleted_project'));
        $this->assertFalse(Schema::hasColumn('backups', 'project_deleted_at'));
        $this->assertFalse(Schema::hasColumn('backups', 'mysql_password_hashes'));
        $userId = $this->makeUser('carol')->id;
        $backupId = DB::table('backups')->insertGetId($this->row($userId, 'carol'));
        DB::table('users')->where('id', $userId)->delete();
        $this->assertNull(DB::table('backups')->find($backupId));

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('backups')->insert($this->row(null, 'dave'));
    }

    /**
     * SQLite rebuilds the table for each change. With the foreign keys enforced, dropping the old one would delete
     * every item of every backup and clear each schedule's last backup; the rebuild must touch neither, both ways.
     */
    public function test_on_sqlite_the_rebuild_keeps_the_items_and_schedules_that_point_at_backups(): void
    {
        $this->bootInMemoryDatabase();
        $user = $this->makeUser('erin');
        $backup = $this->backup($user->id, 'erin');
        DB::table('backup_items')->insert(['backup_id' => $backup->id, 'remote_path' => "erin/{$backup->id}/home.tar.gz", 'size_bytes' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('backup_schedules')->insert(['user_id' => $user->id, 'container_id' => $backup->container_id, 'cron' => '0 3 * * *', 'last_backup_id' => $backup->id, 'created_at' => now(), 'updated_at' => now()]);
        $migration = require base_path(self::MIGRATION);

        $migration->down();
        $this->assertSame(1, DB::table('backup_items')->where('backup_id', $backup->id)->count());
        $this->assertSame($backup->id, DB::table('backup_schedules')->value('last_backup_id'));

        $migration->up();
        $this->assertSame(1, DB::table('backup_items')->where('backup_id', $backup->id)->count());
        $this->assertSame($backup->id, DB::table('backup_schedules')->value('last_backup_id'));
        $this->assertSame($user->id, DB::table('backups')->where('id', $backup->id)->value('user_id'));
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'), 'the foreign keys are enforced again');
    }

    public function test_on_mysql_the_key_is_dropped_before_the_column_changes_and_comes_back(): void
    {
        $queries = $this->queriesOn('mysql');
        $joined = implode("\n", $queries);

        $drop = $this->indexOf($queries, 'drop foreign key `backups_user_id_foreign`');
        $change = $this->indexOf($queries, 'modify `user_id` bigint unsigned null');
        $add = $this->indexOf($queries, 'add constraint `backups_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete cascade');

        $this->assertTrue($drop < $change && $change < $add, $joined);
        $this->assertStringContainsString('add `deleted_project` json null', $joined);
    }

    private function backup(?int $userId, string $username, mixed $deletedAt = null): BackupRecord
    {
        return BackupRecord::query()->forceCreate([
            ...$this->row($userId, $username),
            'project_deleted_at' => $deletedAt,
        ]);
    }

    /** @return array<string, mixed> */
    private function row(?int $userId, string $username): array
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => '/opt/panelalpha/backups/disk', 'credentials' => null],
        );

        return [
            'user_id' => $userId,
            'username' => $username,
            'container_id' => $container->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** @param list<string> $queries */
    private function indexOf(array $queries, string $needle): int
    {
        foreach ($queries as $i => $query) {
            if (str_contains($query, $needle)) {
                return $i;
            }
        }

        $this->fail("No query holds `{$needle}`:\n".implode("\n", $queries));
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
