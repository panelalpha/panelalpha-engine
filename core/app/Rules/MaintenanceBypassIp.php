<?php

namespace App\Rules;

use App\System\Project\MaintenanceMode;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An address nginx's `geo` can take as a bypass, not a range that admits every
 * visitor. The value is written into the vhost, so nothing else may pass.
 */
final class MaintenanceBypassIp implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! MaintenanceMode::isBypassAddress(trim($value))) {
            $fail('The :attribute must be an IP address or CIDR range smaller than 0/0.');
        }
    }
}
