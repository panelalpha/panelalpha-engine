<?php

namespace App\Lib\Backup;

use App\Models\Backup as BackupRecord;
use App\Support\EngineSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * How long a deleted project's kept backups stay: days counted from the delete, 0 for until they are deleted. An
 * {@see EngineSetting} over DELETED_PROJECT_BACKUP_DAYS, changed with PUT /system/backup-settings. It is read when it
 * is used, so a change applies to every kept backup at once, those kept before it included.
 */
final class KeptBackupRetention
{
    public const int DEFAULT_DAYS = 30;

    /** Ten years: a longer one is a typing slip, not a retention. */
    public const int MAX_DAYS = 3650;

    public static function setting(): EngineSetting
    {
        return new EngineSetting('DELETED_PROJECT_BACKUP_DAYS', 'env.DELETED_PROJECT_BACKUP_DAYS');
    }

    /** The days in force; a value that is not a whole number in range is the default. */
    public static function days(): int
    {
        $value = self::setting()->value();
        $text = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');
        if ($text === '' || ! ctype_digit($text) || (int) $text > self::MAX_DAYS) {
            return self::DEFAULT_DAYS;
        }

        return (int) $text;
    }

    /** Stores the days; null removes the stored value, so `.env-core` or the default applies again. */
    public static function set(?int $days): void
    {
        self::setting()->set($days === null ? null : (string) $days);
    }

    /** When a backup kept at $deletedAt is pruned; null when kept backups stay until they are deleted. */
    public static function expiresAt(?Carbon $deletedAt, ?int $days = null): ?Carbon
    {
        $days ??= self::days();
        if ($days === 0 || $deletedAt === null) {
            return null;
        }

        return $deletedAt->copy()->addDays($days);
    }

    /**
     * The kept backups past the retention, oldest first; none when they stay until deleted.
     *
     * @return Builder<BackupRecord>
     */
    public static function due(?Carbon $now = null): Builder
    {
        $days = self::days();
        $query = BackupRecord::query()->kept()->orderBy('project_deleted_at')->orderBy('id');
        if ($days === 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('project_deleted_at', '<=', ($now ?? now())->copy()->subDays($days));
    }
}
