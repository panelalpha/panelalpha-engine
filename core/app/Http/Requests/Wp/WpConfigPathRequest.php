<?php

namespace App\Http\Requests\Wp;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A delete refuses a field it does not take rather than dropping it: a misspelt `path` would delete from the
 * wp-config.php of the project's main WordPress. A read takes what it knows.
 */
class WpConfigPathRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->isMethodSafe()) {
            $this->refuseUnknownFields();
        }
    }

    public function rules(): array
    {
        return [
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
            'type' => 'sometimes|string|in:constant,variable,all',
        ];
    }
}
