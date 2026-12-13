<?php

namespace App\Http\Requests\Concerns;

/**
 * A control character in a `start` or `end` date is replaced before the rules run. `date_format`, `after_or_equal` and
 * DateRangeSpan hand the raw value to DateTime::createFromFormat(), which throws on a NUL byte. The replaced value
 * still fails `date_format`, so the caller gets the same 422 as for any other malformed date.
 */
trait MasksControlCharactersInDates
{
    private const CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/';

    protected function maskControlCharactersInDates(): void
    {
        $masked = [];
        foreach (['start', 'end'] as $field) {
            $value = $this->input($field);
            if (is_string($value) && preg_match(self::CONTROL_CHARACTERS, $value) === 1) {
                $masked[$field] = (string) preg_replace(self::CONTROL_CHARACTERS, '?', $value);
            }
        }
        if ($masked !== []) {
            $this->merge($masked);
        }
    }
}
