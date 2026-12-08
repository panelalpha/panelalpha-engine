<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Http\Requests\Concerns\ValidatesPgsqlName;
use App\System\Services\Pgsql\NameLimits;
use Illuminate\Foundation\Http\FormRequest;

class PgsqlUserStoreRequest extends FormRequest
{
    use ResolvesVaultFields;
    use ValidatesPgsqlName;

    protected function prepareForValidation(): void
    {
        $this->resolveVaultFields(['password']);
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => $this->mysqlNameRule(NameLimits::USER),
            'password' => ['string', 'required', 'min:8', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->pgsqlNameMessages('PostgreSQL user name', NameLimits::USER),
            'password.min' => 'Password must be at least 8 characters long.',
        ];
    }
}
