<?php

namespace App\Rules;

use App\System\Project\MaintenanceMode;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The page is written as a static file, so the cap is bytes on disk, not
 * characters in the JSON string.
 */
final class MaintenancePageHtml implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (! is_string($value)) {
            $fail('The :attribute must be HTML text.');

            return;
        }

        if (strlen($value) > MaintenanceMode::MAX_PAGE_BYTES) {
            $fail('The :attribute may be at most '.MaintenanceMode::MAX_PAGE_BYTES.' bytes.');
        }
    }
}
