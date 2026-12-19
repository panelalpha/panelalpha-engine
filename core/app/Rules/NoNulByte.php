<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A NUL byte ends a C string: escapeshellarg() and bcrypt throw on one (a 500), and a stored value is cut at it without a
 * word. A field that reaches either is refused here, by name.
 */
final class NoNulByte implements ValidationRule
{
    /** Laravel skips a rule that is not implicit for a string trim() empties, and a lone `"\0"` is one. */
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && str_contains($value, "\0")) {
            $fail('The :attribute field cannot contain a NUL byte.');
        }
    }
}
