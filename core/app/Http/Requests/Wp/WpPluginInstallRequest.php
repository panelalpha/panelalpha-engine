<?php

namespace App\Http\Requests\Wp;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Rules\WpCliArgument;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{slug?: string, url?: string, file?: string, force?: bool, path?: string|null} validated($key = null, $default = null)
 */
class WpPluginInstallRequest extends FormRequest
{
    use ReportsProblems;

    public function authorize(): bool
    {
        return true;
    }

    /** A field the body does not take is refused rather than dropped, so a misspelt one cannot install something else. */
    protected function prepareForValidation(): void
    {
        $unknown = array_values(array_diff(array_keys($this->all()), array_keys($this->rules())));
        if ($unknown === []) {
            return;
        }

        throw ProblemException::of(array_map(
            static fn (string $key): array => [
                'field' => $key,
                'code' => 'unknown_field',
                'message' => "`{$key}` is not a field of this body.",
            ],
            $unknown
        ));
    }

    public function rules(): array
    {
        return [
            'slug' => ['required_without_all:url,file', 'prohibits:url,file', 'string', new WpCliArgument(WpCliArgument::SLUG)],
            'url' => ['sometimes', 'string', 'max:2048', 'url:https', 'prohibits:file'],
            'file' => ['sometimes', 'string', 'max:4096', new WpCliArgument],
            'force' => 'sometimes|boolean',
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
