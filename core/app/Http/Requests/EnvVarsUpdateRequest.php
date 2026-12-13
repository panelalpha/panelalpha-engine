<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ReportsProblems;
use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Models\User;
use App\Rules\EnvVarKeys;
use App\Rules\EnvVarKeysNotReserved;
use App\Rules\EnvVarValues;
use Illuminate\Foundation\Http\FormRequest;

class EnvVarsUpdateRequest extends FormRequest
{
    use ReportsProblems;
    use ResolvesVaultFields;

    /** `env_vars` as the caller sent it, before its vault references were read. */
    private mixed $sentEnvVars = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->sentEnvVars = $this->input('env_vars');
        $this->resolveVaultFields(['env_vars']);
    }

    /** `env_vars` as sent, so the keys a vault reference set can be told apart. */
    public function sentEnvVars(): mixed
    {
        return $this->sentEnvVars;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'env_vars' => ['present', 'array', 'max:200', new EnvVarKeys, new EnvVarKeysNotReserved($this->storedEnvVars()), new EnvVarValues],
            'env_vars.*' => ['string', 'nullable', 'max:8192'],
            'replace' => ['sometimes', 'boolean'],
            'apply' => ['sometimes', 'in:none,recreate'],
        ];
    }

    /** @return array<string, string> */
    private function storedEnvVars(): array
    {
        $username = $this->route('username');

        return (is_string($username) ? User::findByUsername($username) : null)?->getEnvVars() ?? [];
    }

    /**
     * @return array<string, array{expected: string, examples?: list<string>}>
     */
    protected function expectations(): array
    {
        return [
            'env_vars' => [
                'expected' => 'an object of KEY: "value" strings, at most 200, and no name the engine sets itself; an empty object clears every key with replace',
                'examples' => ['{"APP_ENV": "production"}'],
            ],
            'env_vars.*' => ['expected' => 'a string of at most 8192 characters without a NUL byte, or null to remove the key'],
            'replace' => ['expected' => 'a boolean: true, false, 1 or 0', 'examples' => ['true', 'false']],
            'apply' => ['expected' => 'one of: none, recreate', 'examples' => ['recreate', 'none']],
        ];
    }
}
