<?php

namespace App\System\Project\Backup;

use App\Exceptions\ProblemException;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;

/**
 * A backup holding PostgreSQL databases makes no new project: it is restored only into the project it was taken of,
 * since a new one could not be given the PostgreSQL users that sign in to them.
 */
final class PgsqlNotCarried
{
    public const string CODE = 'restore_into_pgsql_unsupported';

    public const string ITEM_TYPE = 'pgsql_database';

    /** @throws ProblemException 422 `restore_into_pgsql_unsupported` naming `backup` */
    public static function assertNone(BackupRecord $record): void
    {
        $record->loadMissing('items');
        $databases = self::named($record->items->map(static fn (BackupItem $item): array => $item->details ?? [])->all());
        if ($databases !== []) {
            throw ProblemException::one('backup', self::CODE, self::message('This backup', $databases));
        }
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $items  each item's details, `type` and `name`
     * @return list<string> the PostgreSQL databases among them
     */
    public static function named(array $items): array
    {
        $names = [];
        foreach ($items as $item) {
            $name = $item['name'] ?? null;
            if (($item['type'] ?? null) === self::ITEM_TYPE && is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** @param  list<string>  $databases */
    public static function message(string $subject, array $databases): string
    {
        return $subject.' holds PostgreSQL databases ('.implode(', ', $databases).'), which are restored only into the '
            .'project they were taken of: a new project could not be given the PostgreSQL users that sign in to them.';
    }
}
