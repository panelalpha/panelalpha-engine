<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

class UserPhpUpdateCustomIniSettingsRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    /** A misspelt `replace` would otherwise merge without a word. */
    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function rules(): array
    {
        return [
            'php_version' => 'string|required',
            'settings' => 'array|present',
            'settings.*' => 'nullable|string',
            'replace' => 'sometimes|boolean',
        ];
    }
}
