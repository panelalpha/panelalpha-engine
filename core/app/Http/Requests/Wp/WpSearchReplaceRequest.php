<?php

namespace App\Http\Requests\Wp;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Rules\SearchReplaceArgument;
use App\Rules\WpCliArgument;
use App\Rules\WpCliArgumentLength;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A field the body does not take is refused rather than dropped: a misspelt `args` would lose its `--dry-run` and
 * rewrite the database.
 *
 * @method array{search: string, replacement: string, args?: list<string>, path?: string|null} validated($key = null, $default = null)
 */
class WpSearchReplaceRequest extends FormRequest
{
    use RefusesUnknownFields;
    use ReportsProblems;

    /** The longest search, replacement or argument: the search and the replacement share one command line. */
    public const MAX_STRING_BYTES = 32768;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    /** The replacement is untrimmed and may be empty (see AppServiceProvider): '' removes the search string. */
    public function rules(): array
    {
        return [
            'search' => ['required', 'string', new WpCliArgument, new WpCliArgumentLength(self::MAX_STRING_BYTES)],
            'replacement' => ['present', 'string', new WpCliArgument, new WpCliArgumentLength(self::MAX_STRING_BYTES)],
            'args' => 'sometimes|array',
            'args.*' => ['string', new SearchReplaceArgument, new WpCliArgumentLength(self::MAX_STRING_BYTES)],
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
