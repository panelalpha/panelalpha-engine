<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $backup_id
 * @property string $remote_path
 * @property int $size_bytes
 * @property ?array $details
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property ?Backup $backup
 *
 * @method static ?BackupItem find(int $id)
 */
class BackupItem extends Model
{
    protected $fillable = [
        'backup_id',
        'remote_path',
        'size_bytes',
        'details',
    ];

    protected $casts = [
        'details' => 'array',
        'size_bytes' => 'integer',
    ];

    public const string TYPE_CONFIG = 'config';

    /** The items a restore selects and puts back; a container's account config follows its files, and the manifest is read, never restored. */
    public const array RESTORED_TYPES = ['files', 'volume', 'database', 'pgsql_database'];

    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }

    public function isRestored(): bool
    {
        return in_array($this->details['type'] ?? null, self::RESTORED_TYPES, true);
    }

    public function contentType(): string
    {
        return str_ends_with($this->remote_path, '.json') ? 'application/json' : 'application/gzip';
    }
}
