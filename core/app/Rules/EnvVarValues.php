<?php

namespace App\Rules;

use Closure;

/**
 * The values an env_vars map may carry: a NUL cannot be written into `.env`, and the container
 * runtime refuses to start with one. Line breaks stay allowed; `.env` escapes them.
 */
final class EnvVarValues implements ProblemRule
{
    use RaisesProblem;

    public const CODE = 'env_vars_nul_byte';

    public const EXPECTED = 'a value without a NUL byte';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        foreach ($value as $key => $entry) {
            if (! is_string($entry) || ! str_contains($entry, "\0")) {
                continue;
            }

            $this->reject([
                'field' => $attribute.'.'.$key,
                'code' => self::CODE,
                'message' => "The value of {$key} contains a NUL byte, which an environment variable cannot hold.",
                'expected' => self::EXPECTED,
            ], $fail);

            return;
        }
    }
}
