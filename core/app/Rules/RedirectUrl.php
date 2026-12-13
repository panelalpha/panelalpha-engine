<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A redirect target written verbatim into nginx's `return 301 "<url>"` in the
 * shared proxy vhost, which the `url` rule alone does not make safe: `$` is a
 * variable there (an unknown one fails the reload for every site), a quote,
 * backslash or backtick changes the string, and whitespace, `;` or a brace
 * ends the directive. Only an http or https target is one a browser follows: any
 * other scheme the `url` rule accepts (`ftp:`, `mailto:`, ...) takes the whole
 * domain to an address the visitor's browser cannot open.
 */
final class RedirectUrl implements ValidationRule
{
    private const FORBIDDEN = '/[\s"\'\\\\$;{}`]/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail('The :attribute must be a URL.');

            return;
        }

        if (preg_match(self::FORBIDDEN, $value) === 1) {
            $fail('The :attribute must not contain whitespace, a quote, a backslash, `$`, `;`, `{`, `}` or a backtick.');

            return;
        }

        if (! in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $fail('The :attribute must be an http or https URL.');
        }
    }
}
