<?php

namespace App\Rules;

use App\System\Project\SitePasswordProtection;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A site password's username, held to the grammar SitePasswordProtection::set() enforces. It runs on a blank string
 * too: Laravel skips every rule that is not implicit for a string trim() empties, so `"   "`, `"\0"` and `"\t"` passed
 * the request and set() threw on them (500). An absent or null username still passes: it means no username.
 */
final class SiteUsername implements ValidationRule
{
    public bool $implicit = true;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && $value !== '' && ! SitePasswordProtection::isValidUsername($value)) {
            $fail('The :attribute must be 1-'.SitePasswordProtection::USERNAME_MAX_LENGTH.' characters without a colon, control characters or spaces around it.');
        }
    }
}
