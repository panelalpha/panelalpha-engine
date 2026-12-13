<?php

namespace App\Http\Requests\Concerns;

use App\Auth\ApiSurface;
use Illuminate\Validation\Validator;

/**
 * `routes`: a list of distinct operations of this API, checked in one pass after `routes` itself passed (an array of at
 * most MAX_ROUTES). Per-element rules (`routes.*` with `distinct` and an `in:` list of every operation) were expanded
 * for each element before the size was checked, so 5000 entries held a PHP worker for a minute and ended in a 500.
 */
trait ValidatesApiOperations
{
    public const MAX_ROUTES = 2000;

    /** @return list<string|object> */
    protected static function routesListRules(string $presence): array
    {
        return [$presence, 'nullable', 'array', 'min:1', 'max:'.self::MAX_ROUTES];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [$this->checkOperations(...)];
    }

    private function checkOperations(Validator $validator): void
    {
        $routes = $this->input('routes');
        if ($validator->errors()->has('routes') || ! is_array($routes)) {
            return;
        }

        $known = array_flip(ApiSurface::all());
        $seen = [];
        foreach ($routes as $index => $route) {
            $key = "routes.{$index}";
            if (! is_string($route)) {
                $validator->errors()->add($key, "The {$key} field must be a string.");
            } elseif (! isset($known[$route])) {
                $validator->errors()->add($key, $route.' is not an operation of this API; write one as its method, '
                    .'a space and its path, as the OpenAPI document lists it.');
            } elseif (isset($seen[$route])) {
                $validator->errors()->add($key, "The {$key} field has a duplicate value.");
            } else {
                $seen[$route] = true;
            }
        }
    }
}
