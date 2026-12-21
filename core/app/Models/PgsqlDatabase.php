<?php

namespace App\Models;

use App\Lib\Traits\Models\HasDetails;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $user_id
 * @property string $database
 * @property mixed $size_bytes
 */
class PgsqlDatabase extends Model
{
    use HasDetails, HasFactory;

    /** details key: the names the engine renamed this database from, oldest first. */
    public const RENAMED_FROM = 'renamed_from';

    protected $fillable = [
        'user_id',
        'database',
        'details',
    ];

    protected $casts = [
        'details' => 'array',
    ];
}
