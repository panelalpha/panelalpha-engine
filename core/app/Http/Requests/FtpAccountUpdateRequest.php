<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ReadsFtpQuota;
use App\Http\Requests\Concerns\ResolvesVaultFields;
use Illuminate\Foundation\Http\FormRequest;

class FtpAccountUpdateRequest extends FormRequest
{
    use ReadsFtpQuota;
    use ResolvesVaultFields;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['password']);
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * An omitted quota/unlimited_quota pair leaves the quota as it is, which
     * getQuota() alone cannot tell apart from "set it to 0".
     */
    public function quotaProvided(): bool
    {
        return $this->has('quota') || $this->has('unlimited_quota');
    }

    public function rules(): array
    {
        return [
            // An empty password changes nothing; sent alone, it answered success and the old password stayed valid.
            'password' => 'required_without_all:quota,unlimited_quota|nullable|string|min:8|max:255|not_regex:'.FtpAccountStoreRequest::CONTROL_CHARACTERS,
            'unlimited_quota' => 'boolean',
            'quota' => self::quotaRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'password.required_without_all' => 'Enter a new password, or a quota to change.',
            'password.min' => 'Password must be at least 8 characters long.',
            'password.max' => 'Password cannot be longer than 255 characters.',
            'password.not_regex' => FtpAccountStoreRequest::CONTROL_CHARACTERS_MESSAGE,
            'quota.min' => 'Quota must be a positive number.',
            'quota.required_if_declined' => self::QUOTA_REQUIRED_MESSAGE,
        ];
    }
}
