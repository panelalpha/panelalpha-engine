<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Http\Requests\Concerns\ValidatesMysqlName;
use Illuminate\Foundation\Http\FormRequest;

class MysqlUserStoreRequest extends FormRequest
{
    use RefusesUnknownFields;
    use ResolvesVaultFields;
    use ValidatesMysqlName;

    /**
     * A `host` or `role` is not taken: the user would be created for any host with no grants instead. Refused before a
     * vault reference is read, so a refused body uses no entry.
     */
    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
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
            'name' => $this->mysqlNameRule(32),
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
            ...$this->mysqlNameMessages('MySQL user name', 32),
            'password.min' => 'Password must be at least 8 characters long.',
            'password.not_regex' => FtpAccountStoreRequest::CONTROL_CHARACTERS_MESSAGE,
        ];
    }
}
