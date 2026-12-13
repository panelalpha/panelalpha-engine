<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ValidatesApiOperations;
use App\Http\Requests\Concerns\ValidatesTokenLists;
use App\Rules\TokenLifetime;
use App\Rules\TokenName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ApiTokenStoreRequest extends FormRequest
{
    use RefusesUnknownFields;
    use ValidatesApiOperations;
    use ValidatesTokenLists;

    /** A misspelt `routes` or `projects` would otherwise mint a token that reaches everything. */
    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function rules(): array
    {
        return [
            'name' => TokenName::rules(),
            'expires_in' => ['sometimes', 'nullable', 'string', 'max:16', new TokenLifetime],
            'routes' => self::routesListRules('sometimes'),
            'projects' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_PROJECTS],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [$this->checkOperations(...), $this->checkProjects(...)];
    }

    public function messages(): array
    {
        return [
            'routes.min' => 'A token limited to no operation is not a limit the engine can store; revoke the token to stop it.',
        ];
    }
}
