<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesVaultFields;
use Illuminate\Foundation\Http\FormRequest;

class MysqlUserChangePasswordRequest extends FormRequest
{
    use ResolvesVaultFields;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['password']);
    }

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        return [
            'password' => [
                'string',
                'required',
                'min:8',
                'max:255',
                // MySQL would store one holding a NUL as a password no client can send back.
                'not_regex:'.FtpAccountStoreRequest::CONTROL_CHARACTERS,
            ],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages()
    {
        return [
            'password.min' => 'Password must be at least 8 characters long.',
            'password.not_regex' => FtpAccountStoreRequest::CONTROL_CHARACTERS_MESSAGE,
        ];
    }
}
