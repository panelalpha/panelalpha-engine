<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A token's name, the same at the API and the console: one line of at most 255 characters, so `api:token:list` shows
 * each token on one row.
 */
class TokenName implements ValidationRule
{
    public const MAX_LENGTH = 255;

    /** @return list<mixed> */
    public static function rules(): array
    {
        return ['required', 'string', 'max:'.self::MAX_LENGTH, new self];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            $fail('The name must be one line, without a tab, a line break or another control character.');
        }
    }
}
