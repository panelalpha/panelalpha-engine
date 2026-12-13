<?php

namespace App\System\Services\Mysql;

use App\Models\User;
use App\System\Services\Mysql;

/**
 * Which tables of a source project differ from its paired target: structure by
 * `SHOW CREATE TABLE`, data by `CHECKSUM TABLE`. A table whose two checksums are
 * still those the last copy or push between the pair recorded ({@see TableBaseline})
 * holds the same data: a WordPress copy writes the target's own address into it,
 * so its raw checksums never match.
 */
class TableDiff
{
    private const AUTO_INCREMENT_OPTION = '/ AUTO_INCREMENT=\d+/';

    public function __construct(
        private readonly Mysql $mysql,
    ) {}

    /**
     * The names are the source project's, so they can be handed straight back to
     * a push that selects tables.
     *
     * @return array{
     *     tables_structure_diff: list<array{database: string, name: string}>,
     *     tables_data_diff: list<array{database: string, name: string}>
     * }
     */
    public function between(User $source, User $target): array
    {
        $tables = $this->mysql->tables();
        $sourcePrefix = $source->getMysqlPrefix();
        $targetPrefix = $target->getMysqlPrefix();
        $structure = [];
        $data = [];
        $recorded = TableBaseline::recorded($source, $target);

        foreach ($source->mysqlDatabases as $row) {
            $from = $row->database;
            $to = DatabaseCopier::mapName($from, $sourcePrefix, $targetPrefix);
            $targetNames = $tables->names($to);

            foreach ($tables->names($from) as $name) {
                $difference = $this->tableDifference($tables, $from, $to, $name, $targetNames, $recorded);
                if ($difference['structure']) {
                    $structure[] = ['database' => $from, 'name' => $name];
                }
                if ($difference['data']) {
                    $data[] = ['database' => $from, 'name' => $name];
                }
            }
        }

        return [
            'tables_structure_diff' => $structure,
            'tables_data_diff' => $data,
        ];
    }

    /**
     * A table the target does not hold at all is a structure difference; its
     * data is not compared, because there is nothing to compare against.
     *
     * @param  list<string>  $targetNames
     * @param  array<string, array<string, string>>  $recorded  {@see TableBaseline::recorded()}
     * @return array{structure: bool, data: bool}
     */
    private function tableDifference(
        Tables $tables,
        string $from,
        string $to,
        string $name,
        array $targetNames,
        array $recorded,
    ): array {
        if (! in_array($name, $targetNames, true)) {
            return ['structure' => true, 'data' => false];
        }

        $fromChecksum = $tables->checksum($from, $name);
        $toChecksum = $tables->checksum($to, $name);

        return [
            'structure' => $this->definition($tables, $from, $name) !== $this->definition($tables, $to, $name),
            'data' => $fromChecksum !== $toChecksum
                && ! TableBaseline::alike($recorded, $from, $to, $name, $fromChecksum, $toChecksum),
        ];
    }

    /** The table's `SHOW CREATE TABLE` without its next AUTO_INCREMENT value, which is data state, not schema. */
    private function definition(Tables $tables, string $database, string $name): ?string
    {
        $statement = $tables->createStatement($database, $name);

        return $statement === null ? null : preg_replace(self::AUTO_INCREMENT_OPTION, '', $statement);
    }
}
