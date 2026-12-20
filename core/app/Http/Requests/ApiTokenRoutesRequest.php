<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ValidatesApiOperations;
use Illuminate\Foundation\Http\FormRequest;

class ApiTokenRoutesRequest extends FormRequest
{
    use RefusesUnknownFields;
    use ValidatesApiOperations;

    /** A misspelt `routes` beside the real one would otherwise be dropped without a word. */
    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function rules(): array
    {
        return [
            'routes' => self::routesListRules('present'),
        ];
    }

    public function messages(): array
    {
        return [
            'routes.min' => 'A token limited to no operation is not a limit the engine can store; revoke the token to stop it.',
        ];
    }

    /** @return list<string>|null the operations the token may call, null for every one */
    public function routes(): ?array
    {
        $routes = $this->validated('routes');

        return $routes === null ? null : array_values($routes);
    }
}
