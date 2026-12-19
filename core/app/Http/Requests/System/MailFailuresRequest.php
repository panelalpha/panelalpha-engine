<?php

namespace App\Http\Requests\System;

use App\Lib\Mail\EximFailureLog;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class MailFailuresRequest extends FormRequest
{
    public const SINCE_EXPECTED = 'an ISO 8601 date and time (2026-12-06T21:00:00Z) or Unix seconds';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'since' => ['nullable', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || self::time($value) === null) {
                    $fail('The since value must be '.self::SINCE_EXPECTED.'.');
                }
            }],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.EximFailureLog::MAX_LIMIT],
        ];
    }

    /** Unix seconds of `since`, or the last EximFailureLog::DEFAULT_WINDOW_SECONDS without one. */
    public function since(): int
    {
        return $this->filled('since')
            ? (int) self::time((string) $this->input('since'))
            : time() - EximFailureLog::DEFAULT_WINDOW_SECONDS;
    }

    public function limit(): int
    {
        return $this->filled('limit') ? $this->integer('limit') : EximFailureLog::DEFAULT_LIMIT;
    }

    /** The last second with a four-digit year, as the date form allows: 9999-12-31T23:59:59Z. */
    private const MAX_SECONDS = 253402300799;

    /**
     * Unix seconds, or a date and time with an offset or Z; null for anything else. A date or time that does not
     * exist (February 30, 24:00) is refused rather than moved to the one DateTime would roll it over to.
     */
    private static function time(string $value): ?int
    {
        if (preg_match('/^\d{1,12}$/', $value) === 1) {
            return (int) $value <= self::MAX_SECONDS ? (int) $value : null;
        }
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)[T ](\d\d):(\d\d)(?::(\d\d)(?:\.\d+)?)?(?:Z|[+-](\d\d):?(\d\d))$/i', $value, $m) !== 1) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?? 0) > 59
            || (int) ($m[7] ?? 0) > 23 || (int) ($m[8] ?? 0) > 59) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }
}
