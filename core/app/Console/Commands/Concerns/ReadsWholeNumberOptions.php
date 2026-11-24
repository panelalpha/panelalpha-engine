<?php

namespace App\Console\Commands\Concerns;

/** For a command whose option takes a count: a value that is not one is refused, never read as 0. */
trait ReadsWholeNumberOptions
{
    /** The option's whole number, $default when it is not given; null, said, when it is not a whole number of at least $min. */
    protected function wholeNumberOption(string $name, int $min, ?int $default = null): ?int
    {
        $value = $this->option($name);
        if ($value === null || $value === '') {
            return $default;
        }
        $value = trim((string) $value);
        if (preg_match('/^\d+$/', $value) !== 1 || (int) $value < $min) {
            $this->error("--{$name} takes a whole number of at least {$min}, not '{$value}'.");

            return null;
        }

        return (int) $value;
    }
}
