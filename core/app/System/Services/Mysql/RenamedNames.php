<?php

namespace App\System\Services\Mysql;

use App\Models\MysqlDatabase;
use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;

/**
 * The names a database or user had before the engine renamed it, kept on its row, and the target names a push follows
 * them to: the target's site runs on the new name, not the one its prefix maps to.
 */
final class RenamedNames
{
    /** Keeps the row's current name among the ones it was renamed from, then gives it $newName. */
    public static function rename(MysqlDatabase|PgsqlDatabase|PgsqlUser $row, string $column, string $newName): void
    {
        $row->setDetails([$row::RENAMED_FROM => array_values(array_unique([...self::previous($row), (string) $row->{$column}]))]);
        $row->{$column} = $newName;
        $row->save();
    }

    /**
     * Each mapped name the target no longer owns, followed to the name the engine renamed it to. A renamed name another
     * source name maps onto by its own name stays that one's.
     *
     * @param  array<string, string>  $mapped  source name => the name it maps to on the target
     * @param  list<MysqlDatabase|PgsqlDatabase|PgsqlUser>  $rows  the target's rows
     * @return array<string, string> source name => target name
     */
    public static function follow(array $mapped, array $rows, string $column): array
    {
        $owned = array_map(static fn (MysqlDatabase|PgsqlDatabase|PgsqlUser $row): string => (string) $row->{$column}, $rows);
        $renamedTo = self::renamedTo($rows, $column);
        $names = [];
        foreach ($mapped as $source => $dest) {
            $current = $renamedTo[$dest] ?? null;
            $names[$source] = ! in_array($dest, $owned, true) && $current !== null && ! in_array($current, $mapped, true)
                ? $current
                : $dest;
        }

        return $names;
    }

    /**
     * @param  list<MysqlDatabase|PgsqlDatabase|PgsqlUser>  $rows
     * @return array<string, string> a name a row was renamed from => the row's name now
     */
    private static function renamedTo(array $rows, string $column): array
    {
        $renamedTo = [];
        foreach ($rows as $row) {
            foreach (self::previous($row) as $old) {
                $renamedTo[$old] = (string) $row->{$column};
            }
        }

        return $renamedTo;
    }

    /** @return list<string> */
    private static function previous(MysqlDatabase|PgsqlDatabase|PgsqlUser $row): array
    {
        $names = $row->getDetails()[$row::RENAMED_FROM] ?? [];

        return array_values(array_filter(is_array($names) ? $names : [], is_string(...)));
    }
}
