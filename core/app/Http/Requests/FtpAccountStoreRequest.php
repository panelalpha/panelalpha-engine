<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ReadsFtpQuota;
use App\Http\Requests\Concerns\RefusesMissingProject;
use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Rules\DomainName;
use Illuminate\Foundation\Http\FormRequest;

class FtpAccountStoreRequest extends FormRequest
{
    use ReadsFtpQuota;
    use RefusesMissingProject;
    use ResolvesVaultFields;

    /**
     * A tab, CR, line break or other control character in an FTP or SFTP password. pure-pw reads the password as a line,
     * so a line break failed the create with a 500, and pure-ftpd never accepted a tab or CR at login: the account was
     * created and could not log in.
     */
    public const CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/';

    public const CONTROL_CHARACTERS_MESSAGE = 'Password cannot contain a tab, a line break or another control character.';

    /** A control character the broker refuses, and a colon, which pure-pw stores as `_`: the login would open another folder. */
    private const DIRECTORY_REFUSED = '/[\x00-\x1F\x7F:]/';

    protected function prepareForValidation(): void
    {
        $this->refuseMissingProject();
        $this->resolveVaultFields(['password']);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user' => 'string|required|alpha_num:ascii|max:32',
            'domain' => 'string|required|regex:'.DomainName::REGEX,
            'password' => 'required|string|min:8|max:255|not_regex:'.self::CONTROL_CHARACTERS,
            'directory' => 'string|nullable|max:4096|not_regex:'.self::DIRECTORY_REFUSED,
            'unlimited_quota' => 'boolean',
            'quota' => self::quotaRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'user.alpha_num' => 'Username can only contain letters and numbers.',
            'user.max' => 'Username cannot be longer than 32 characters.',
            'domain.regex' => 'Invalid domain format.',
            'password.required' => 'Password is required.',
            'password.min' => 'Password must be at least 8 characters long.',
            'password.max' => 'Password cannot be longer than 255 characters.',
            'password.not_regex' => self::CONTROL_CHARACTERS_MESSAGE,
            'directory.max' => 'Directory path is too long (maximum 4096 characters).',
            'directory.not_regex' => 'Directory cannot contain a colon, a tab, a line break or another control character.',
            'quota.min' => 'Quota must be a positive number.',
            'quota.required_if_declined' => self::QUOTA_REQUIRED_MESSAGE,
        ];
    }
}
