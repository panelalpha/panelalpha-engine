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

    /** Unix seconds, or a date and time with an offset or Z; null for anything else. */
    private static function time(string $value): ?int
    {
        if (preg_match('/^\d{1,12}$/', $value) === 1) {
            return (int) $value;
        }
        if (preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:?\d\d)$/i', $value) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }
}
