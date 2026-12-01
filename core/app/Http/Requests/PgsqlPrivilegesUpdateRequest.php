<?php

namespace App\Http\Requests;

use App\System\Services\Pgsql\Privileges;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class PgsqlPrivilegesUpdateRequest extends FormRequest
{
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
            'privileges' => ['string', 'required', $this->onlyKnownPrivileges(...)],
        ];
    }

    /** Every comma-separated entry must be one of {@see Privileges::available()}. */
    private function onlyKnownPrivileges(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }
        foreach (explode(',', $value) as $privilege) {
            if (! in_array(trim($privilege), Privileges::available(), true)) {
                $fail('Invalid value. Allowed: '.implode(', ', Privileges::available()).'.');

                return;
            }
        }
    }
}
