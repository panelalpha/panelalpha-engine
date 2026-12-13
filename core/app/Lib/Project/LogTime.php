<?php

namespace App\Lib\Project;

use Illuminate\Support\Carbon;

/**
 * A point in a log, as the log endpoints take it: Docker's --since/--until
 * form, an RFC 3339 time or a duration back from now.
 */
final class LogTime
{
    /** \z, since $ also matches before a final newline. */
    public const PATTERN = '/^(\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:\d{2}))?|(\d+(ms|s|m|h))+)\z/';

    public const EXPECTED = 'an RFC 3339 time (2026-10-03T12:00:00Z) or a duration back from now (10m, 2h, 1h30m)';

    private const DURATION = '/^(\d+(ms|s|m|h))+\z/';

    private const UNIT_MILLISECONDS = ['ms' => 1, 's' => 1000, 'm' => 60000, 'h' => 3600000];

    /** Docker reads a duration into Go's time.Duration, nanoseconds in a signed 64-bit integer: 2562047h and a bit. */
    private const float MAX_DURATION_NANOSECONDS = 9223372036854775807.0;

    private const TIME_PARTS = '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(?:Z|[+-](\d{2}):(\d{2})))?\z/';

    public static function isDuration(string $value): bool
    {
        return preg_match(self::DURATION, $value) === 1;
    }

    /**
     * Written as {@see PATTERN} and a time Docker can read too: a duration past what Docker holds, or a 13th month,
     * matched the pattern, and Docker's refusal came back as if it were the log.
     */
    public static function isValid(string $value): bool
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            return false;
        }

        return self::isDuration($value) ? self::durationFits($value) : self::isRealTime($value);
    }

    private static function durationFits(string $value): bool
    {
        preg_match_all('/(\d+)(ms|s|m|h)/', $value, $parts, PREG_SET_ORDER);
        $nanoseconds = 0.0;
        foreach ($parts as [, $amount, $unit]) {
            $nanoseconds += (float) $amount * self::UNIT_MILLISECONDS[$unit] * 1_000_000;
        }

        return $nanoseconds <= self::MAX_DURATION_NANOSECONDS;
    }

    private static function isRealTime(string $value): bool
    {
        if (preg_match(self::TIME_PARTS, $value, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return false;
        }

        return (int) ($part[4] ?? 0) < 24 && (int) ($part[5] ?? 0) < 60 && (int) ($part[6] ?? 0) < 60
            && (int) ($part[7] ?? 0) < 24 && (int) ($part[8] ?? 0) < 60;
    }

    /** The instant a time names, or a duration counts back to from now. */
    public static function instant(string $value): Carbon
    {
        if (! self::isDuration($value)) {
            return Carbon::parse($value);
        }

        preg_match_all('/(\d+)(ms|s|m|h)/', $value, $parts, PREG_SET_ORDER);
        $milliseconds = 0;
        foreach ($parts as [, $amount, $unit]) {
            $milliseconds += (int) $amount * self::UNIT_MILLISECONDS[$unit];
        }

        return Carbon::now()->subMilliseconds($milliseconds);
    }
}
