<?php

namespace App\Rules;

use Closure;

/** A quota of 0 inodes leaves the account no room to make its own home: the setup fails on its first mkdir. */
final class InodesAboveZero implements ProblemRule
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
            'message' => 'The inodes limit must be -1 for unlimited, or 1 or more: a project cannot set up its home with 0 inodes.',
            'expected' => self::EXPECTED,
            'examples' => ['-1', '500000'],
        ], $fail);
    }
}
