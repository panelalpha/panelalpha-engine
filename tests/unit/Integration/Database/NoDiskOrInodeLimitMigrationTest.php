<?php

namespace Tests\Integration\Database;

use App\Lib\Limits\ResourceLimit;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A disk or inode limit of 0 put no quota on the account before 0 became a real cap. A project stored with 0 must keep
 * running without a limit after the upgrade, not be shrunk to the smallest quota on its next configure.
 */
class NoDiskOrInodeLimitMigrationTest extends TestCase
{
    use InMemoryDatabase;

    private const MIGRATION = 'database/migrations/2026_12_12_000000_store_no_disk_or_inode_limit_as_unlimited.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    /** Only the two limits whose 0 changed meaning move; a 0 elsewhere still caps what it capped. */
    public function test_a_stored_zero_disk_or_inode_limit_becomes_unlimited_and_nothing_else_changes(): void
    {
        $zero = $this->makeUser('zero', ['disk_space_limit' => 0, 'inodes_limit' => 0, 'cpu_limit' => 0, 'mysql_databases_limit' => 0]);
        $asString = $this->makeUser('asstring', ['disk_space_limit' => '0', 'inodes_limit' => 0.0]);
        $capped = $this->makeUser('capped', ['disk_space_limit' => 500, 'inodes_limit' => 100000]);
        $unset = $this->makeUser('unset', ['disk_space_limit' => ResourceLimit::UNLIMITED, 'inodes_limit' => null]);
        $bare = $this->makeUser('bare', ['template' => 'default']);

        $this->migrate();

        $this->assertSame(ResourceLimit::UNLIMITED, $zero->refresh()->getDiskSpaceLimit());
        $this->assertSame(ResourceLimit::UNLIMITED, $zero->getInodesLimit());
        $this->assertSame(0.0, $zero->getCpuLimit());
        $this->assertSame(0, $zero->getMysqlDatabasesLimit());

        $this->assertSame(ResourceLimit::UNLIMITED, $asString->refresh()->getDiskSpaceLimit());
        $this->assertSame(ResourceLimit::UNLIMITED, $asString->getInodesLimit());

        $this->assertSame(500, $capped->refresh()->getDiskSpaceLimit());
        $this->assertSame(100000, $capped->getInodesLimit());

        $this->assertSame(ResourceLimit::UNLIMITED, $unset->refresh()->getDiskSpaceLimit());
        $this->assertNull($unset->getInodesLimit());

        $this->assertArrayNotHasKey('disk_space_limit', $bare->refresh()->getDetails());
        $this->assertArrayNotHasKey('inodes_limit', $bare->getDetails());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $user = $this->makeUser('twice', ['disk_space_limit' => 0, 'inodes_limit' => 7]);

        $this->migrate();
        $once = $user->refresh()->getDetails();
        $this->migrate();

        $this->assertSame($once, $user->refresh()->getDetails());
        $this->assertSame(ResourceLimit::UNLIMITED, $user->getDiskSpaceLimit());
        $this->assertSame(7, $user->getInodesLimit());
    }

    /** The file is checked first: requiring a missing file is a fatal error that would stop the whole run. */
    private function migrate(): void
    {
        $this->assertFileExists(base_path(self::MIGRATION), 'no migration turns a stored 0 disk or inode limit into -1');
        (require base_path(self::MIGRATION))->up();
    }
}
