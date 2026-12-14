<?php

namespace App\Http\Requests\Wp;

use App\Rules\WpCliArgument;
use Closure;

/**
 * The {user} path parameter is a WP-CLI positional argument, so it gets the
 * create's login rule here instead of a route constraint: a login starting with
 * '-' is then the same 422 as on the create, not a 404 that reads like a
 * missing user. Validation runs before the project is read, so no WP-CLI call
 * happens for a refused value.
 */
trait ChecksWpUserParameter
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return array_merge(parent::validationData(), ['user' => $this->route('user')]);
    }

    /** @return array<string, array<int, mixed>> */
    protected function userParameterRules(): array
    {
        return ['user' => ['required', 'string', new WpCliArgument(WpCliArgument::LOGIN), self::wholeUserId()]];
    }

    /** WP-CLI reads any numeric value as a user ID cast to a whole number, so `1.5` or `1e0` would be user 1. */
    protected static function wholeUserId(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && is_numeric($value) && ! ctype_digit($value)) {
                $fail('The :attribute must be a whole-number user ID or a login.');
            }
        };
    }
}
