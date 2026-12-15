<?php

namespace App\Http\Requests\Wp;

use App\Rules\WpCliArgument;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{email?: string|null, role?: string|null, display_name?: string|null, first_name?: string|null, last_name?: string|null, path?: string|null} validated($key = null, $default = null)
 */
class WpUserUpdateRequest extends FormRequest
{
    use ChecksWpUserParameter;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->userParameterRules() + [
            'email' => 'sometimes|nullable|email',
            // A role WP-CLI gets as an argument: "administrator\0" reached it as administrator.
            'role' => ['sometimes', 'nullable', 'string', new WpCliArgument(WpCliArgument::SLUG)],
            // WordPress keeps a display name in a 250-character column and answers a longer one with an unknown error.
            'display_name' => 'sometimes|nullable|string|max:250',
            'first_name' => 'sometimes|nullable|string',
            'last_name' => 'sometimes|nullable|string',
            'password' => 'sometimes|nullable|string|min:8',
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
