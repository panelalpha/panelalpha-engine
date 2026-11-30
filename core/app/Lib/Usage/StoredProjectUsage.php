<?php

namespace App\Lib\Usage;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * One row per project with its latest measurements: disk use, and this month's transfer and visitors. Each sampler
 * writes only its own columns, so a project can have one without the other.
 */
final class StoredProjectUsage
{
    private const TABLE = 'project_usage';

    /**
     * @param  list<array<string, mixed>>  $rows  each with `username` and the columns named
     * @param  list<string>  $columns
     */
    public static function write(array $rows, array $columns): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table(self::TABLE)->upsert($chunk, ['username'], $columns);
        }
    }

    public static function forget(string $username): void
    {
        DB::table(self::TABLE)->where('username', $username)->delete();
    }

    public static function forgetDeletedProjects(): void
    {
        DB::table(self::TABLE)->whereNotIn('username', User::query()->select('username'))->delete();
    }

    /**
     * Every row, read in one query. Every project view reads this, so a table not migrated yet means nothing
     * measured, not a 500.
     *
     * @return array<string, object> username => row
     */
    public static function all(): array
    {
        try {
            return DB::table(self::TABLE)->orderBy('username')->get()->keyBy('username')->all();
        } catch (QueryException) {
            return [];
        }
    }

    public static function of(string $username): ?object
    {
        try {
            return DB::table(self::TABLE)->where('username', $username)->first();
        } catch (QueryException) {
            return null;
        }
    }
}
