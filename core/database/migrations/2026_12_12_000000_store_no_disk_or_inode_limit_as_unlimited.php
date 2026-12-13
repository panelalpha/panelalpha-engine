<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A stored disk or inode limit of 0 meant no quota, but 0 is a real cap (the smallest quota setquota can hold), so the
 * next configure would shrink such a project to it. Their 0 becomes -1, how "no limit" is stored. Every other limit
 * is left alone.
 */
return new class extends Migration
{
    private const LIMITS = ['disk_space_limit', 'inodes_limit'];

    private const UNLIMITED = -1;

    public function up(): void
    {
        DB::table('users')->orderBy('id')->select(['id', 'details'])->chunk(200, function ($users): void {
            foreach ($users as $user) {
                $details = json_decode((string) $user->details, true);
                if (! is_array($details)) {
                    continue;
                }

                $changed = false;
                foreach (self::LIMITS as $key) {
                    if (self::isZero($details[$key] ?? null)) {
                        $details[$key] = self::UNLIMITED;
                        $changed = true;
                    }
                }

                if ($changed) {
                    DB::table('users')->where('id', $user->id)->update(['details' => json_encode($details)]);
                }
            }
        });
    }

    /** No down: after this a 0 is a cap someone set on purpose, and turning -1 back into 0 would cap it. */
    public function down(): void {}

    /** 0 kept as a string or a float is the same limit. */
    private static function isZero(mixed $value): bool
    {
        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && (float) $value === 0.0;
    }
};
