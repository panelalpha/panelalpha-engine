<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** `max:` counts characters; a value written to a file or a config line is capped in bytes. */
final class MaxBytes implements ValidationRule
{
    public function __construct(private readonly int $max) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > $this->max) {
            $fail("The :attribute may be at most {$this->max} bytes ({$this->max} plain ASCII characters, fewer with accented letters or emoji).");
        }
    }
}
