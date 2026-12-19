<?php

namespace App\Rules;

use App\Lib\Ssl\Issuers;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** The ACME directory the client talks to: an http(s) URL, one of the shorthands, or empty for the default. */
final class AcmeDirectoryUrl implements ValidationRule
{
    /** A value that is not text is refused before it is read as text. */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }
        if (! is_string($value)) {
            $this->refuse($fail);

            return;
        }
        if (trim($value) === '' || Issuers::isDirectoryShorthand($value)) {
            return;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            $this->refuse($fail);
        }
    }

    private function refuse(Closure $fail): void
    {
        $fail('The :attribute must be an http or https URL, or one of: '.implode(', ', array_keys(Issuers::DIRECTORY_SHORTHANDS)).'.');
    }
}
