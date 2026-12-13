<?php

namespace App\Rules;

use App\Lib\Project\RuntimeSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** lsphp_settings whose worker count lsphp could not run with ({@see RuntimeSettings::lsphpProblem()}). */
final class LsphpWorkerCount implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = RuntimeSettings::lsphpProblem($value);
        if ($problem !== null) {
            $fail($problem);
        }
    }
}
