<?php

namespace App\System\Project\Backup;

use App\Models\BackupItem;
use Illuminate\Support\Collection;

/** A restore's only/exclude filter: {files?: bool, volumes?: list<string>, databases?: list<string>, pgsql_databases?: list<string>}. */
final class ItemFilter
{
    public static function isNonEmpty(array $filter): bool
    {
        if (($filter['files'] ?? false) === true) {
            return true;
        }

        if (($filter['volumes'] ?? []) !== []) {
            return true;
        }

        if (($filter['databases'] ?? []) !== [] || ($filter['pgsql_databases'] ?? []) !== []) {
            return true;
        }

        return false;
    }

    /**
     * @param  Collection<int, BackupItem>  $items
     * @return Collection<int, BackupItem>
     */
    public static function select(Collection $items, array $only, array $exclude): Collection
    {
        if (! self::isNonEmpty($only) && ! self::isNonEmpty($exclude)) {
            return $items;
        }

        if (self::isNonEmpty($only)) {
            return $items->filter(
                fn (BackupItem $item): bool => self::matches($item, $only),
            )->values();
        }

        return $items->filter(
            fn (BackupItem $item): bool => ! self::matches($item, $exclude),
        )->values();
    }

    /**
     * The database names $filter gives that none of $items holds, under the key each was given in. Ignored, a misspelt
     * name in `exclude` restores the database it was meant to keep.
     *
     * @param  Collection<int, BackupItem>  $items
     * @return array<string, list<string>>
     */
    public static function unknownDatabases(Collection $items, array $filter): array
    {
        $unknown = [];
        foreach (['databases' => 'database', 'pgsql_databases' => 'pgsql_database'] as $key => $type) {
            $held = $items
                ->filter(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === $type)
                ->map(static fn (BackupItem $item): mixed => $item->details['name'] ?? null)
                ->all();
            $given = array_filter((array) ($filter[$key] ?? []), 'is_string');
            $names = array_values(array_unique(array_filter($given, static fn (string $name): bool => ! in_array($name, $held, true))));
            if ($names !== []) {
                $unknown[$key] = $names;
            }
        }

        return $unknown;
    }

    private static function matches(BackupItem $item, array $filter): bool
    {
        $type = $item->details['type'] ?? null;
        $name = $item->details['name'] ?? null;

        return match ($type) {
            'files' => ($filter['files'] ?? false) === true,
            'volume' => is_string($name) && in_array($name, $filter['volumes'] ?? [], true),
            'database' => is_string($name) && in_array($name, $filter['databases'] ?? [], true),
            'pgsql_database' => is_string($name) && in_array($name, $filter['pgsql_databases'] ?? [], true),
            default => false,
        };
    }
}
