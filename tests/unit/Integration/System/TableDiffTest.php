<?php

namespace Tests\Integration\System;

use App\Models\User;
use App\System\Services\Mysql;
use App\System\Services\Mysql\TableBaseline;
use App\System\Services\Mysql\TableDiff;
use App\System\Services\Mysql\Tables;
use PDO;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

class TableDiffTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_changed_row_is_a_data_diff_and_a_changed_definition_is_a_structure_diff(): void
    {
        $diff = (new TableDiff($this->mysqlReturning($this->tablesDouble())))->between(
            $this->userWithDatabase('alice', 'alice_wp'),
            $this->userWithDatabase('bob', 'bob_wp'),
        );

        $this->assertSame(
            [['database' => 'alice_wp', 'name' => 'wp_posts']],
            $diff['tables_structure_diff']
        );
        $this->assertSame(
            [['database' => 'alice_wp', 'name' => 'wp_posts']],
            $diff['tables_data_diff']
        );
    }

    public function test_a_table_the_target_does_not_hold_is_a_structure_diff_only(): void
    {
        $diff = (new TableDiff($this->mysqlReturning($this->tablesDouble(targetNames: []))))->between(
            $this->userWithDatabase('alice', 'alice_wp'),
            $this->userWithDatabase('bob', 'bob_wp'),
        );

        $this->assertSame(
            [['database' => 'alice_wp', 'name' => 'wp_posts']],
            $diff['tables_structure_diff']
        );
        $this->assertSame([], $diff['tables_data_diff']);
    }

    public function test_identical_tables_are_not_reported(): void
    {
        $diff = (new TableDiff($this->mysqlReturning($this->tablesDouble(identical: true))))->between(
            $this->userWithDatabase('alice', 'alice_wp'),
            $this->userWithDatabase('bob', 'bob_wp'),
        );

        $this->assertSame([], $diff['tables_structure_diff']);
        $this->assertSame([], $diff['tables_data_diff']);
    }

    public function test_a_different_auto_increment_counter_is_not_a_structure_diff(): void
    {
        $diff = (new TableDiff($this->mysqlReturning($this->tablesDouble(identical: true, autoIncrement: true))))->between(
            $this->userWithDatabase('alice', 'alice_wp'),
            $this->userWithDatabase('bob', 'bob_wp'),
        );

        $this->assertSame([], $diff['tables_structure_diff']);
    }

    /**
     * A WordPress copy writes the staging's own address into `wp_options`, so the two raw checksums differ
     * on a copy nobody has touched. Without the record of the copy the table is listed forever.
     */
    public function test_a_table_both_sides_still_hold_as_the_copy_left_it_is_not_a_data_diff(): void
    {
        [$live, $staging, $tables] = $this->copiedPair();

        $diff = (new TableDiff($this->mysqlReturning($tables)))->between($live, $staging);

        $this->assertSame([], $diff['tables_structure_diff']);
        $this->assertSame([], $diff['tables_data_diff']);
    }

    public function test_the_record_of_a_copy_answers_a_push_either_way(): void
    {
        [$live, $staging, $tables] = $this->copiedPair();

        $diff = (new TableDiff($this->mysqlReturning($tables)))->between($staging, $live);

        $this->assertSame([], $diff['tables_data_diff']);
    }

    public function test_a_write_to_the_source_since_the_copy_is_a_data_diff(): void
    {
        [$live, $staging, $tables] = $this->copiedPair();
        $tables->checksums['bob_wp.wp_options'] = '3';

        $diff = (new TableDiff($this->mysqlReturning($tables)))->between($staging, $live);

        $this->assertSame([['database' => 'bob_wp', 'name' => 'wp_options']], $diff['tables_data_diff']);
    }

    public function test_a_write_to_the_target_since_the_copy_is_a_data_diff(): void
    {
        [$live, $staging, $tables] = $this->copiedPair();
        $tables->checksums['alice_wp.wp_options'] = '3';

        $diff = (new TableDiff($this->mysqlReturning($tables)))->between($staging, $live);

        $this->assertSame([['database' => 'bob_wp', 'name' => 'wp_options']], $diff['tables_data_diff']);
    }

    public function test_a_push_of_the_changed_table_clears_it_again(): void
    {
        [$live, $staging, $tables] = $this->copiedPair();
        $tables->checksums['bob_wp.wp_options'] = '3';
        $baseline = new TableBaseline($tables);
        $pushed = $baseline->read($staging, [['database' => 'bob_wp', 'name' => 'wp_options']]);
        $tables->checksums['alice_wp.wp_options'] = '4';
        $baseline->record($staging, $live, $pushed, replace: false);

        $diff = (new TableDiff($this->mysqlReturning($tables)))->between($staging, $live->refresh());

        $this->assertSame([], $diff['tables_data_diff']);
    }

    public function test_two_projects_that_are_not_a_staging_pair_record_nothing(): void
    {
        $alice = $this->userWithDatabase('alice', 'alice_wp');
        $bob = $this->userWithDatabase('bob', 'bob_wp');
        $tables = $this->checksumsDouble(['alice_wp.wp_options' => '1', 'bob_wp.wp_options' => '2']);
        $baseline = new TableBaseline($tables);
        $baseline->record($alice, $bob, $baseline->read($alice), replace: true);

        $diff = (new TableDiff($this->mysqlReturning($tables)))->between($alice, $bob->refresh());

        $this->assertSame([['database' => 'alice_wp', 'name' => 'wp_options']], $diff['tables_data_diff']);
    }

    /**
     * Live `alice` and her staging `bob`, just copied: the copy rewrote the address in `bob_wp.wp_options`, so its
     * checksum is 2 against the live 1, and the copy recorded both.
     *
     * @return array{User, User, Tables} the Tables double is {@see checksumsDouble()}, whose checksums a test may change
     */
    private function copiedPair(): array
    {
        $live = $this->userWithDatabase('alice', 'alice_wp');
        $staging = $this->userWithDatabase('bob', 'bob_wp');
        $staging->staging = $live->id;
        $staging->save();

        $tables = $this->checksumsDouble(['alice_wp.wp_options' => '1']);
        $baseline = new TableBaseline($tables);
        $read = $baseline->read($live);
        $tables->checksums['bob_wp.wp_options'] = '2';
        $baseline->record($live, $staging, $read, replace: true);

        return [$live->refresh(), $staging->refresh(), $tables];
    }

    /**
     * One `wp_options` table in each database, with the same definition on both sides and the checksums given,
     * which a test may change.
     *
     * @param array<string, string> $checksums `database.table` => checksum
     */
    private function checksumsDouble(array $checksums): Tables
    {
        return new class ($checksums) extends Tables {
            /**
             * @param array<string, string> $checksums
             */
            public function __construct(public array $checksums)
            {
                parent::__construct(new PDO('sqlite::memory:'));
            }

            public function names(string $database): array
            {
                return ['wp_options'];
            }

            public function createStatement(string $database, string $table): ?string
            {
                return 'CREATE A';
            }

            public function checksum(string $database, string $table): ?string
            {
                return $this->checksums[$database.'.'.$table] ?? null;
            }
        };
    }

    private function userWithDatabase(string $name, string $database): User
    {
        $user = $this->makeUser($name, ['mysql_prefix' => $name . '_']);
        $user->mysqlDatabases()->create(['database' => $database]);

        return $user->refresh();
    }

    private function mysqlReturning(Tables $tables): Mysql
    {
        return new class ($tables) extends Mysql {
            public function __construct(private Tables $tables)
            {
                parent::__construct(null);
            }

            public function tables(): Tables
            {
                return $this->tables;
            }
        };
    }

    /**
     * A source and a target table named `wp_posts`: the source definition is
     * always A, the target's is B unless `$identical`, and the source checksum
     * is 1 while the target's is 2. With `$autoIncrement` each side carries its
     * own next counter value in the table options.
     *
     * @param list<string>|null $targetNames
     */
    private function tablesDouble(?array $targetNames = null, bool $identical = false, bool $autoIncrement = false): Tables
    {
        $targetNames ??= ['wp_posts'];

        return new class ($targetNames, $identical, $autoIncrement) extends Tables {
            /**
             * @param list<string> $targetNames
             */
            public function __construct(private array $targetNames, private bool $identical, private bool $autoIncrement)
            {
                parent::__construct(new PDO('sqlite::memory:'));
            }

            public function names(string $database): array
            {
                return $database === 'bob_wp' ? $this->targetNames : ['wp_posts'];
            }

            public function createStatement(string $database, string $table): ?string
            {
                $definition = $database === 'alice_wp' || $this->identical ? 'CREATE A' : 'CREATE B';
                if (! $this->autoIncrement) {
                    return $definition;
                }

                return "{$definition} (\n  `ID` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  PRIMARY KEY (`ID`)\n)"
                    .' ENGINE=InnoDB AUTO_INCREMENT='.($database === 'alice_wp' ? '5120' : '4980')
                    .' DEFAULT CHARSET=utf8mb4';
            }

            public function checksum(string $database, string $table): ?string
            {
                return $database === 'alice_wp' || $this->identical ? '1' : '2';
            }
        };
    }
}
