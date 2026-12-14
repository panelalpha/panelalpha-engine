<?php

namespace App\Http\Requests\Wp;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/** A field it does not take is refused rather than dropped: a misspelt `reassign` would delete the user's content. */
class WpUserPathRequest extends FormRequest
{
    use ChecksWpUserParameter;
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function rules(): array
    {
        return $this->userParameterRules() + [
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
            'reassign' => ['sometimes', 'nullable', 'string', self::wholeUserId()],
        ];
    }
}
