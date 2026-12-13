<?php

namespace App\Http\Requests\Wp;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{password: string, path?: string|null} validated($key = null, $default = null)
 */
class WpUserPasswordRequest extends FormRequest
{
    use ChecksWpUserParameter;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->userParameterRules() + [
            'password' => 'required|string|min:8',
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
