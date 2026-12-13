<?php

namespace Tests\Unit\System\Project\Backup;

use App\System\Project\Backup\DatabaseRestore;
use App\System\Project\Backup\DumpedDatabases;
use PHPUnit\Framework\TestCase;

/**
 * A database restored from a backup goes back behind a dump of its own state. One that is no longer on the server has
 * no state, and its dump would fail every restore of it.
 */
class DatabaseRestoreTest extends TestCase
{
    public function test_a_database_lost_from_the_server_is_created_and_filled_from_the_backup(): void
    {
        $databases = $this->databases(onServer: []);

        (new DatabaseRestore($databases, '/staging/'))->restore('alice_wp', '/staging/alice_wp.sql.gz');

        $this->assertSame([
            'dump alice_wp /staging/pre-restore-alice_wp.sql.gz',
            'exists alice_wp',
            'create alice_wp',
            'restore alice_wp /staging/alice_wp.sql.gz',
        ], $databases->journal);
    }

    public function test_a_failed_load_into_a_recreated_database_removes_it_again(): void
    {
        $databases = $this->databases(onServer: [], failingLoads: ['/staging/alice_wp.sql.gz']);
        $restore = new DatabaseRestore($databases, '/staging/');

        try {
            $restore->restore('alice_wp', '/staging/alice_wp.sql.gz');
            $this->fail('the failed load was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('loading /staging/alice_wp.sql.gz failed', $e->getMessage());
        }

        $this->assertSame('drop alice_wp', end($databases->journal));
        $this->assertFalse($restore->undoFailed());
    }

    /** A later step of the same restore fails: the database it had to create goes again, as it was before. */
    public function test_a_rollback_removes_a_database_the_restore_created_and_puts_back_one_it_dumped(): void
    {
        $databases = $this->databases(onServer: ['alice_shop']);
        $restore = new DatabaseRestore($databases, '/staging/');
        $restore->restore('alice_wp', '/staging/alice_wp.sql.gz');
        $restore->restore('alice_shop', '/staging/alice_shop.sql.gz');
        $databases->journal = [];

        $restore->rollBack();

        $this->assertSame([
            'restore alice_shop /staging/pre-restore-alice_shop.sql.gz',
            'drop alice_wp',
        ], $databases->journal);
        $this->assertFalse($restore->undoFailed());
    }

    /** Only a database the server lacks is created: any other dump failure still fails the restore before a load. */
    public function test_a_dump_that_fails_while_the_database_is_there_still_fails_the_restore(): void
    {
        $databases = $this->databases(onServer: ['alice_wp']);
        $databases->dumpFails = true;

        try {
            (new DatabaseRestore($databases, '/staging/'))->restore('alice_wp', '/staging/alice_wp.sql.gz');
            $this->fail('the failed dump was not reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('mysqldump failed: alice_wp', $e->getMessage());
        }

        $this->assertNotContains('create alice_wp', $databases->journal);
        $this->assertNotContains('restore alice_wp /staging/alice_wp.sql.gz', $databases->journal);
    }

    /**
     * @param  list<string>  $onServer
     * @param  list<string>  $failingLoads
     */
    private function databases(array $onServer, array $failingLoads = []): DumpedDatabases
    {
        return new class ($onServer, $failingLoads) implements DumpedDatabases {
            /** @var list<string> */
            public array $journal = [];

            public bool $dumpFails = false;

            /**
             * @param  list<string>  $onServer
             * @param  list<string>  $failingLoads
             */
            public function __construct(private array $onServer, private array $failingLoads) {}

            public function dump(string $name, string $dest): void
            {
                $this->journal[] = "dump {$name} {$dest}";
                if ($this->dumpFails || ! in_array($name, $this->onServer, true)) {
                    throw new \RuntimeException("mysqldump failed: {$name}");
                }
            }

            public function restore(string $name, string $sqlGzPath, ?int $timeout = null): void
            {
                $this->journal[] = "restore {$name} {$sqlGzPath}";
                if (in_array($sqlGzPath, $this->failingLoads, true)) {
                    throw new \RuntimeException("loading {$sqlGzPath} failed");
                }
            }

            public function exists(string $name): bool
            {
                $this->journal[] = "exists {$name}";

                return in_array($name, $this->onServer, true);
            }

            public function create(string $name): void
            {
                $this->journal[] = "create {$name}";
                $this->onServer[] = $name;
            }

            public function drop(string $name): void
            {
                $this->journal[] = "drop {$name}";
                $this->onServer = array_values(array_diff($this->onServer, [$name]));
            }
        };
    }
}
