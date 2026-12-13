<?php

namespace App\Http\Requests\Wp;

use App\Rules\WpCliArgument;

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
        return ['user' => ['required', 'string', new WpCliArgument(WpCliArgument::LOGIN)]];
    }
}
