<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ResolvesVaultFields;
use App\Lib\Vault\ProjectSettingVaultTypes;
use Illuminate\Foundation\Http\FormRequest;

class ProjectSettingUpdateRequest extends FormRequest
{
    use ResolvesVaultFields;

    protected function prepareForValidation(): void
    {
        $type = ProjectSettingVaultTypes::typeFor((string) $this->route('key'));
        if ($type !== null && is_string($this->input('value'))) {
            $this->resolveVaultFields(['value'], ['value' => [$type]]);
        }
    }

    /**
     * Longest value a setting takes, in characters. The longest real one is a
     * `registry-auth` with several registries (a JSON key file per line is
     * about 2.5 KB); a longer body is refused before any setting reads it.
     */
    public const int MAX_VALUE = 16384;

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
            'value' => ['required', 'string', 'max:'.self::MAX_VALUE],
        ];
    }
}
