<?php

namespace App\Models;

use App\Lib\Traits\Models\HasDetails;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql\SsoAccount;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $user_id
 * @property string $token
 * @property Carbon $expires_at
 * @property User $user
 *
 * @method static MysqlSsoToken create(array $params)
 */
class MysqlSsoToken extends Model
{
    use HasDetails, HasFactory, Prunable;

    protected $fillable = [
        'user_id',
        'token',
        'expires_at',
        'details',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'details' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Take a token out of the table and return it, once. Whoever's delete
     * removed the row is the single winner; a concurrent caller gets null.
     */
    public static function claim(string $token): ?self
    {
        /** @var ?self $record */
        $record = self::query()->where('token', $token)->first();

        if ($record === null || self::whereKey($record->id)->delete() !== 1) {
            return null;
        }

        return $record;
    }

    /** Redeemed tokens are deleted on use; this sweeps the ones never redeemed. */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', Carbon::now());
    }

    public function expired(): bool
    {
        return Carbon::now() > $this->expires_at;
    }

    /**
     * @return array{username: string, password: string, host: string}
     */
    public function getCredentials(): array
    {
        return [
            ...(new SsoAccount(app(System::class)->mysql()))->freshCredentials($this->user),
            'host' => AppDatabase::hostname(),
        ];
    }
}
