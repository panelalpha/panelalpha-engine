<?php

namespace App\Http\Requests\Wp;

use Illuminate\Foundation\Http\FormRequest;

class WpUserPathRequest extends FormRequest
{
    use ChecksWpUserParameter;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->userParameterRules() + [
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
            'reassign' => 'sometimes|nullable|string',
        ];
    }
}
