<?php

namespace App\Http\Requests\Wp;

use App\Rules\WpCliArgument;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{login: string, email: string, password: string, role?: string|null, display_name?: string|null, first_name?: string|null, last_name?: string|null, path?: string|null} validated($key = null, $default = null)
 */
class WpUserCreateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'login' => ['required', 'string', new WpCliArgument(WpCliArgument::LOGIN)],
            'email' => ['required', 'email', new WpCliArgument],
            'password' => 'required|string|min:8',
            // A role WP-CLI gets as an argument: "administrator\0" reached it as administrator.
            'role' => ['sometimes', 'nullable', 'string', new WpCliArgument(WpCliArgument::SLUG)],
            // WordPress keeps a display name in a 250-character column and answers a longer one with an unknown error.
            'display_name' => 'sometimes|nullable|string|max:250',
            'first_name' => 'sometimes|nullable|string',
            'last_name' => 'sometimes|nullable|string',
            'send_email' => 'sometimes|boolean',
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
