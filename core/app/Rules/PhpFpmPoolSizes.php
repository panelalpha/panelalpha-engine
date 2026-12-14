<?php

namespace App\Rules;

use App\Lib\Project\RuntimeSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** php_fpm_pool_settings php-fpm would refuse to start the pool with ({@see RuntimeSettings::phpFpmPoolProblem()}). */
final class PhpFpmPoolSizes implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = RuntimeSettings::phpFpmPoolProblem($value);
        if ($problem !== null) {
            $fail($problem);
        }
    }
}
