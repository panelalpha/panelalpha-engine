<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A value the engine hands WP-CLI on its command line. Linux caps one argument at 128 KiB, and the command reaches the
 * shell as one: a longer value fails at the exec, whose error carries the engine's internal command line.
 */
final class WpCliArgumentLength implements ValidationRule
{
    /**
     * @param  bool  $asJson  the value goes to WP-CLI JSON-encoded, so it is measured that way
     */
    public function __construct(
        private readonly int $maxBytes,
        private readonly bool $asJson = false,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        $sent = $this->asJson ? (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $value;
        if (strlen($sent) > $this->maxBytes) {
            $fail("The :attribute is too long: at most {$this->maxBytes} bytes.");
        }
    }
}
