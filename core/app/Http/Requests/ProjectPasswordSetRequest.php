<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Rules\SitePasswordLength;
use App\Rules\SiteUsername;
use App\System\Project\SitePasswordProtection;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A NUL byte in the password is refused here: bcrypt cannot hash one; nor can it read past 72 bytes, so a longer
 * password is refused too ({@see SitePasswordProtection::PASSWORD_MAX_BYTES}). The username arrives untrimmed (see TrimStrings),
 * so a blank one or one with spaces around it is refused rather than turned into no username or another name; SiteUsername
 * also refuses the blank ones Laravel would skip the other rules for.
 */
class ProjectPasswordSetRequest extends FormRequest
{
    use ResolvesVaultFields;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['password']);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'min:1', 'max:255', 'not_regex:/\x00/', new SitePasswordLength],
            'site_username' => ['nullable', new SiteUsername, 'string', 'min:1', 'max:'.SitePasswordProtection::USERNAME_MAX_LENGTH, 'not_regex:'.SitePasswordProtection::USERNAME_REFUSED],
        ];
    }
}
