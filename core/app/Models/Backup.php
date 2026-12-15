<?php

namespace App\Models;

use App\Lib\Backup\ManifestKey\RecordedEncryption;
use App\System\Project\Backup\Manifest\BackupManifest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ?int $user_id
 * @property string $username
 * @property int $container_id
 * @property string $kind
 * @property ?string $note
 * @property ?array $contents
 * @property ?array $async_status
 * @property ?array $restore_details
 * @property ?string $error
 * @property ?Carbon $project_deleted_at
 * @property ?string $project_kind
 * @property ?string $mysql_prefix
 * @property ?array $deleted_project
 * @property ?array<string, string> $mysql_password_hashes
 * @property ?array{sealed: bool, cipher?: string, key_fingerprint?: string} $manifest_encryption
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property ?User $user
 * @property ?BackupContainer $container
 * @property Collection<int, BackupItem> $items
 *
 * @method static ?Backup find(int $id)
 */
class Backup extends Model
{
    /** {@see cleanupStatus()} of a failed backup whose objects are still in its store. */
    public const CLEANUP_PENDING = 'pending';

    protected $fillable = [
        'user_id',
        'username',
        'container_id',
        'kind',
        'note',
        'contents',
        'async_status',
        'restore_details',
        'error',
        'project_deleted_at',
        'project_kind',
        'mysql_prefix',
        'deleted_project',
        'mysql_password_hashes',
        'manifest_encryption',
    ];

    /** A deleted project's MySQL password hashes are never part of a backup's array or JSON. */
    protected $hidden = ['mysql_password_hashes'];

    protected $casts = [
        'contents' => 'array',
        'async_status' => 'array',
        'restore_details' => 'array',
        'project_deleted_at' => 'datetime',
        'deleted_project' => 'array',
        'mysql_password_hashes' => 'encrypted:array',
        'manifest_encryption' => 'array',
    ];

    /**
     * The backups a deleted project left behind: no project, and the time it was deleted. A project created again
     * under the same name has an id of its own, so none of these is ever one of its backups.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeKept(Builder $query): Builder
    {
        return $query->whereNull('user_id')->whereNotNull('project_deleted_at');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function container(): BelongsTo
    {
        return $this->belongsTo(BackupContainer::class, 'container_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BackupItem::class);
    }

    /** The item holding a container account's ~/.panelalpha; null for a backup that holds none. */
    public function accountConfigItem(): ?BackupItem
    {
        return $this->items->first(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === BackupItem::TYPE_CONFIG);
    }

    /** The item holding the manifest, which describes the project as it was backed up; null for a backup without one. */
    public function manifestItem(): ?BackupItem
    {
        return $this->items->first(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === BackupManifest::TYPE);
    }

    /** Keeps how the manifest just written was sealed: with the backup key of $fingerprint, or plain for null. */
    public function recordManifestEncryption(?string $fingerprint): void
    {
        $this->manifest_encryption = RecordedEncryption::record($fingerprint);
        $this->save();
    }

    /** Whether it was taken before backups held the account config: such a backup holds no manifest either. */
    public function predatesAccountConfig(): bool
    {
        return ! $this->items->contains(
            static fn (BackupItem $item): bool => in_array($item->details['type'] ?? null, [BackupItem::TYPE_CONFIG, BackupManifest::TYPE], true),
        );
    }

    /**
     * @param  array{files?: bool, databases?: bool}  $contents
     */
    public static function prepare(
        User $user,
        BackupContainer $container,
        string $source = 'api',
        array $contents = [],
        ?string $note = null,
        string $kind = 'manual',
    ): self {
        $backup = new self;
        $backup->user_id = $user->id;
        $backup->username = $user->username;
        $backup->container_id = $container->id;
        $backup->kind = $kind;
        $backup->note = $note;
        $backup->contents = self::normalizeContents($contents);
        $backup->async_status = [
            'backup' => 'pending',
            'source' => $source,
        ];
        $backup->error = null;
        $backup->save();

        return $backup;
    }

    public function includeFiles(): bool
    {
        return ($this->contents['files'] ?? true) === true;
    }

    public function includeDatabases(): bool
    {
        return ($this->contents['databases'] ?? true) === true;
    }

    public function isScheduled(): bool
    {
        return $this->kind === 'scheduled';
    }

    /**
     * @param  array{files?: bool, databases?: bool}  $contents
     * @return array{files: bool, databases: bool}
     */
    private static function normalizeContents(array $contents): array
    {
        return [
            'files' => ($contents['files'] ?? true) === true,
            'databases' => ($contents['databases'] ?? true) === true,
        ];
    }

    public function saveBackupStatus(string $status, ?string $error = null): void
    {
        $this->setBackupStatus($status);
        $this->saveError($error);
    }

    public function saveRestoreStatus(string $status, ?string $error = null): void
    {
        $this->setRestoreStatus($status);
        $this->saveError($error);
    }

    public function saveDeleteStatus(string $status, ?string $error = null): void
    {
        $this->setDeleteStatus($status);
        $this->saveError($error);
    }

    private function saveError(?string $error): void
    {
        $this->error = $error;
        $this->save();
    }

    public function backupStatus(): ?string
    {
        return $this->asyncStatusValue('backup');
    }

    public function setBackupStatus(?string $status): void
    {
        $this->setAsyncStatusValue('backup', $status);
    }

    /**
     * What a failed backup uploaded is still in its store: its cleanup failed, and backup:failed:clean retries it.
     * Kept beside the backup status, so a failed backup carries it until the objects are gone.
     */
    public function cleanupStatus(): ?string
    {
        return $this->asyncStatusValue('cleanup');
    }

    public function setCleanupStatus(?string $status): void
    {
        $this->setAsyncStatusValue('cleanup', $status);
    }

    /** Set while a backup holds the app stopped, so one whose worker died starts it again. */
    public function appStopped(): bool
    {
        return $this->asyncStatusValue('app') === 'stopped';
    }

    public function saveAppStopped(bool $stopped): void
    {
        $this->setAsyncStatusValue('app', $stopped ? 'stopped' : null);
        $this->save();
    }

    public function restoreStatus(): ?string
    {
        return $this->asyncStatusValue('restore');
    }

    public function setRestoreStatus(?string $status): void
    {
        $this->setAsyncStatusValue('restore', $status);
    }

    public function deleteStatus(): ?string
    {
        return $this->asyncStatusValue('delete');
    }

    public function setDeleteStatus(?string $status): void
    {
        $this->setAsyncStatusValue('delete', $status);
    }

    /**
     * Keeps the task of each operation (backup, restore, delete) as `<operation>_task_id`, and the latest one's as
     * `task_id`. Called before the job is dispatched, so the worker's own writes come after it.
     */
    public function recordTask(string $operation, Task $task): void
    {
        $status = $this->async_status ?? [];
        $status[$operation.'_task_id'] = $task->id;
        $status['task_id'] = $task->id;
        $this->async_status = $status;
        $this->save();
    }

    public function backupProgress(): ?int
    {
        return $this->asyncProgressValue('backup_progress');
    }

    public function setBackupProgress(?int $progress): void
    {
        $this->setAsyncProgressValue('backup_progress', $progress);
    }

    public function restoreProgress(): ?int
    {
        return $this->asyncProgressValue('restore_progress');
    }

    public function setRestoreProgress(?int $progress): void
    {
        $this->setAsyncProgressValue('restore_progress', $progress);
    }

    public function deleteProgress(): ?int
    {
        return $this->asyncProgressValue('delete_progress');
    }

    public function setDeleteProgress(?int $progress): void
    {
        $this->setAsyncProgressValue('delete_progress', $progress);
    }

    private function asyncStatusValue(string $key): ?string
    {
        $status = $this->async_status ?? [];
        $value = $status[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private function setAsyncStatusValue(string $key, ?string $value): void
    {
        $status = $this->async_status ?? [];
        if ($value === null) {
            unset($status[$key]);
        } else {
            $status[$key] = $value;
        }
        $this->async_status = $status;
    }

    private function asyncProgressValue(string $key): ?int
    {
        $status = $this->async_status ?? [];
        $value = $status[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private function setAsyncProgressValue(string $key, ?int $value): void
    {
        $status = $this->async_status ?? [];
        if ($value === null) {
            unset($status[$key]);
        } else {
            $status[$key] = $value;
        }
        $this->async_status = $status;
    }
}
