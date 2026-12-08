<?php

namespace App\Http\Requests\System;

use App\Http\Requests\Concerns\ChangesSettings;
use App\Lib\Deploy\Platform\RecipeSource\RecipeSourceSettings;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class RecipesUpdateRequest extends FormRequest
{
    use ChangesSettings;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'download' => ['sometimes', 'nullable', 'boolean'],
            'source' => ['sometimes', 'nullable', 'string', 'max:500', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! RecipeSourceSettings::validSource($value)) {
                    $fail('The source must be an http or https Git URL with no credentials in it.');
                }
            }],
            'branch' => ['sometimes', 'nullable', 'string', 'max:200', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! RecipeSourceSettings::validBranch($value)) {
                    $fail('The branch must be a plain Git branch name.');
                }
            }],
        ];
    }

    /** @return array{download?: ?bool, source?: ?string, branch?: ?string} */
    public function changes(): array
    {
        $changes = array_intersect_key($this->validated(), array_flip($this->fields()));
        if (array_key_exists('download', $changes) && $changes['download'] !== null) {
            $changes['download'] = filter_var($changes['download'], FILTER_VALIDATE_BOOLEAN);
        }

        return $changes;
    }

    protected function fields(): array
    {
        return ['download', 'source', 'branch'];
    }
}
