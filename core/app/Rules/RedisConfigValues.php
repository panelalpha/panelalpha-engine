<?php

namespace App\Rules;

use App\Lib\Project\RuntimeSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** redis_config that sets a value Redis would refuse ({@see RuntimeSettings::redisProblem()}). */
final class RedisConfigValues implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = RuntimeSettings::redisProblem($value);
        if ($problem !== null) {
            $fail($problem);
        }
    }
}
