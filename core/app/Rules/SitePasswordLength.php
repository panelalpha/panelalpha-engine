<?php

namespace App\Rules;

use App\System\Project\SitePasswordProtection;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A site password bcrypt reads in full: `max:255` counts characters, and bcrypt stops at 72 bytes of them. */
final class SitePasswordLength implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && SitePasswordProtection::passwordTooLong($value)) {
            $fail(SitePasswordProtection::PASSWORD_TOO_LONG);
        }
    }
}
