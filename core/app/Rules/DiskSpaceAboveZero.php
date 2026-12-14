<?php

namespace App\Rules;

use Closure;

/** A 0 MB quota leaves the account no room to make its own home: the setup fails on its first mkdir. */
final class DiskSpaceAboveZero implements ProblemRule
{
    use RaisesProblem;

    public const EXPECTED = '-1 for unlimited, or 1 or more';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_bool($value) || ! is_numeric($value) || (float) $value !== 0.0) {
            return;
        }

        $this->reject([
            'field' => $attribute,
            'code' => $attribute.'_min',
            'message' => 'The disk space limit must be -1 for unlimited, or 1 MB or more: a project cannot set up its home in 0 MB.',
            'expected' => self::EXPECTED,
            'examples' => ['-1', '1024'],
        ], $fail);
    }
}
