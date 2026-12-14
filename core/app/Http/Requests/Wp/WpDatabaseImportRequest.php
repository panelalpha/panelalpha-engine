<?php

namespace App\Http\Requests\Wp;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Rules\WpCliArgument;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A field the body does not take is refused rather than dropped: a misspelt `path` would overwrite the database of
 * the project's main WordPress instead.
 *
 * @method array{file: string, path?: string|null} validated($key = null, $default = null)
 */
class WpDatabaseImportRequest extends FormRequest
{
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
        return [
            'file' => ['required', 'string', new WpCliArgument],
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
