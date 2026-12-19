<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * @property int $id
 * @property string $domain
 * @property int $attempts
 * @property ?Carbon $next_attempt_at
 * @property ?string $last_reason
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class CertificateAttempt extends Model
{
    protected $fillable = [
        'domain',
        'attempts',
        'next_attempt_at',
        'last_reason',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
    ];

    public static function for(string $domain): ?self
    {
        /** @var ?self */
        return self::query()->where('domain', $domain)->first();
    }

    /**
     * Drops the backoff of names that were deleted or are added anew: a name added again would otherwise wait out the
     * backoff the earlier domain of that name ran up. A failure is logged, as the change of the domain itself stands.
     */
    public static function forget(string ...$domains): void
    {
        if ($domains === []) {
            return;
        }

        try {
            self::query()->whereIn('domain', array_values(array_unique($domains)))->delete();
        } catch (\Throwable $e) {
            Log::warning('Could not forget the certificate attempts of '.implode(', ', $domains).': '.$e->getMessage());
        }
    }

    public function isDue(Carbon $now): bool
    {
        return $this->next_attempt_at === null || $this->next_attempt_at->lessThanOrEqualTo($now);
    }
}
