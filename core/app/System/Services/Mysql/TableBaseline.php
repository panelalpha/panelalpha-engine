<?php

namespace App\System\Services\Mysql;

use App\Models\User;

/**
 * The checksums a staging pair's tables had when a copy or a push last made them alike. Between WordPress sites the
 * copy writes the target's own address into the tables it copies, so such a table never checksums the same on both
 * sides; it is still alike while neither side has moved from what was recorded here. The record is kept on the
 * staging project of the pair, under {@see DETAIL}.
 */
final class TableBaseline
{
    /** The `details` key of the staging project that holds the pair's record. */
    public const string DETAIL = 'table_baseline';

    public function __construct(
        private readonly Tables $tables,
    ) {}

    /**
     * The source's checksums, read before it is copied: a write that lands while the copy runs then still shows as a
     * difference instead of being taken for part of the copy.
     *
     * @param  list<array{database: string, name: string}>|null  $selection  only these tables; null for every table of the source
     * @return list<array{database: string, name: string, checksum: string}>
     */
    public function read(User $source, ?array $selection = null): array
    {
        $tables = $selection ?? $this->allTables($source);
        $read = [];
        foreach ($tables as $table) {
            $checksum = $this->tables->checksum($table['database'], $table['name']);
            if ($checksum !== null) {
                $read[] = ['database' => $table['database'], 'name' => $table['name'], 'checksum' => $checksum];
            }
        }

        return $read;
    }

    /**
     * Once a copy or push from $source into $target finished: each table {@see read()} read, against the target's
     * copy as it is now. A copy of whole databases ($replace) replaces the record; a push of some tables adds to it.
     * Nothing is recorded for a pair that is not a live project and its staging.
     *
     * @param  list<array{database: string, name: string, checksum: string}>  $sourceChecksums
     */
    public function record(User $source, User $target, array $sourceChecksums, bool $replace): void
    {
        $holder = self::holder($source, $target);
        if ($holder === null) {
            return;
        }

        $entries = $replace ? [] : self::entries($holder);
        $sourcePrefix = $source->getMysqlPrefix();
        $targetPrefix = $target->getMysqlPrefix();
        foreach ($sourceChecksums as $table) {
            $to = DatabaseCopier::mapName($table['database'], $sourcePrefix, $targetPrefix);
            $from = self::qualified($table['database'], $table['name']);
            $into = self::qualified($to, $table['name']);
            $targetChecksum = $this->tables->checksum($to, $table['name']);
            if ($targetChecksum === null) {
                unset($entries[self::key($from, $into)]);

                continue;
            }
            $entries[self::key($from, $into)] = [$from => $table['checksum'], $into => $targetChecksum];
        }

        $holder->setDetails([self::DETAIL => $entries]);
        $holder->save();
    }

    /**
     * What the last copy or push between $source and $target recorded, for {@see alike()}; empty when they are not a
     * live project and its staging, or nothing was recorded.
     *
     * @return array<string, array<string, string>>
     */
    public static function recorded(User $source, User $target): array
    {
        $holder = self::holder($source, $target);

        return $holder === null ? [] : self::entries($holder);
    }

    /**
     * Whether $from.$name and $to.$name, at the checksums they have now, are still as the copy or push that made
     * $recorded left them.
     *
     * @param  array<string, array<string, string>>  $recorded  {@see recorded()}
     */
    public static function alike(
        array $recorded,
        string $from,
        string $to,
        string $name,
        ?string $fromChecksum,
        ?string $toChecksum,
    ): bool {
        if ($fromChecksum === null || $toChecksum === null) {
            return false;
        }

        $fromName = self::qualified($from, $name);
        $toName = self::qualified($to, $name);
        $entry = $recorded[self::key($fromName, $toName)] ?? null;

        return is_array($entry)
            && ($entry[$fromName] ?? null) === $fromChecksum
            && ($entry[$toName] ?? null) === $toChecksum;
    }

    /**
     * @return list<array{database: string, name: string}>
     */
    private function allTables(User $source): array
    {
        $tables = [];
        foreach ($source->mysqlDatabases as $row) {
            foreach ($this->tables->names($row->database) as $name) {
                $tables[] = ['database' => $row->database, 'name' => $name];
            }
        }

        return $tables;
    }

    /** The staging project of the pair, which holds its record; null when neither is the other's staging. */
    private static function holder(User $a, User $b): ?User
    {
        if ($a->staging !== null && (int) $a->staging === (int) $b->getKey()) {
            return $a;
        }
        if ($b->staging !== null && (int) $b->staging === (int) $a->getKey()) {
            return $b;
        }

        return null;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function entries(User $holder): array
    {
        $entries = $holder->getDetails()[self::DETAIL] ?? [];

        return is_array($entries) ? $entries : [];
    }

    private static function qualified(string $database, string $table): string
    {
        return $database.'.'.$table;
    }

    /** One key for the pair of tables whichever way the push between them goes. */
    private static function key(string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }
}
