<?php

namespace App\Lib\Project\Restore;

use App\Exceptions\ProblemException;
use App\Lib\Backup\Stored\ProjectBackupLocation;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Stored\StoredManifest;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use Illuminate\Support\Facades\Log;

/** The manifest of a backup of a project that still exists, checked against its recorded checksum: the project as backed up. */
final readonly class BackedUpManifest
{
    public const string FIELD = 'backup';

    public function __construct(private StoredBackups $library) {}

    public static function make(): self
    {
        return new self(app(StoredBackups::class));
    }

    /** {@see make()} for the API request that asks for a restore into a new project: only the manifest is read, with a short deadline. */
    public static function inRequest(): self
    {
        return new self(app(StoredBackups::class)->withDeadline());
    }

    /**
     * Null without a manifest, or with one that could not describe a section a restore reads.
     *
     * @throws ProblemException 409 `checksum_mismatch`, 422 `manifest_invalid`, 502 `store_unreachable`
     */
    public function of(BackupRecord $record): ?StoredBackup
    {
        $record->loadMissing(['items', 'container']);
        $item = $record->manifestItem();
        $container = $record->container;
        if ($item === null || $container === null) {
            return null;
        }
        $location = new ProjectBackupLocation($container, $record->username, $record->id);
        $manifest = $this->library->manifestAt($this->library->storage($container), $item->remote_path, $location, self::FIELD);
        self::assertRecorded($manifest, $item);

        return self::describesTheProject($manifest, $record) ? new StoredBackup($location, $manifest, []) : null;
    }

    /** @throws ProblemException 409 `checksum_mismatch` for a manifest the store holds in place of the one the backup wrote */
    private static function assertRecorded(StoredManifest $manifest, BackupItem $item): void
    {
        if (hash_equals((string) ($item->details['sha256'] ?? ''), $manifest->sha256())) {
            return;
        }

        throw ProblemException::conflict(
            self::FIELD,
            'checksum_mismatch',
            "The manifest of backup {$item->backup_id} in its store is not the one the backup wrote.",
        );
    }

    private static function describesTheProject(StoredManifest $manifest, BackupRecord $record): bool
    {
        $unread = array_intersect($manifest->incomplete(), StoredManifest::RESTORED_SECTIONS);
        if ($unread === []) {
            return true;
        }
        Log::warning("Backup {$record->id} of '{$record->username}' is restored into a new project from the project as it is now: "
            .'its manifest could not describe the '.implode(', ', $unread).'.');

        return false;
    }
}
