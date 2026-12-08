<?php

namespace App\Lib\Ssl;

use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * The authority refused an order on a rate limit: an expected state, not a fault. It names when to ask again, from its
 * Retry-After header or, failing that, the "retry after <time> UTC" Let's Encrypt writes into the problem's detail.
 */
final class RateLimited extends RuntimeException
{
    public function __construct(string $message, public readonly ?Carbon $retryAfter, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** @param  int|null  $retryAt  a Unix time from the Retry-After header */
    public static function from(string $detail, ?int $retryAt, ?Throwable $previous = null): self
    {
        $retryAfter = $retryAt !== null && $retryAt > 0 ? Carbon::createFromTimestampUTC($retryAt) : self::fromDetail($detail);

        return new self($detail, $retryAfter, $previous);
    }

    private static function fromDetail(string $detail): ?Carbon
    {
        if (preg_match('/retry after (\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}) UTC/i', $detail, $m) !== 1) {
            return null;
        }

        try {
            return Carbon::parse($m[1], 'UTC');
        } catch (Throwable) {
            return null;
        }
    }
}
