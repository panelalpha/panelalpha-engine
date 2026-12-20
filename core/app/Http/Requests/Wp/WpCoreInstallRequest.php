<?php

namespace App\Http\Requests\Wp;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{url: string, title: string, admin_user: string, admin_email: string, admin_password: string, path?: string|null} validated($key = null, $default = null)
 */
class WpCoreInstallRequest extends FormRequest
{
    /** wp_users.user_login: WordPress creates no administrator with a longer login, and the install still succeeds. */
    public const ADMIN_USER_MAX_LENGTH = 60;

    /** wp_users.user_email: the same for a longer e-mail. */
    public const ADMIN_EMAIL_MAX_LENGTH = 100;

    /** WordPress names the user's profile URL after the login's letters and digits, and creates no user without one. */
    public const ADMIN_USER_LETTER_OR_DIGIT = '/[A-Za-z0-9]/';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'url' => 'required|string',
            'title' => 'required|string',
            'admin_user' => ['required', 'string', 'max:'.self::ADMIN_USER_MAX_LENGTH, 'regex:'.self::ADMIN_USER_LETTER_OR_DIGIT],
            'admin_email' => ['required', 'email', 'max:'.self::ADMIN_EMAIL_MAX_LENGTH],
            'admin_password' => 'required|string|min:8',
            'skip_email' => 'sometimes|boolean',
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
