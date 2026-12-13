<?php

namespace App\Http\Requests\Wp;

use App\Rules\WpCliArgumentLength;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{value: string, path?: string|null} validated($key = null, $default = null)
 */
class WpOptionSetRequest extends FormRequest
{
    /** The longest value, JSON-encoded as `wp option update` gets it; a wp-config value is capped lower still. */
    public const MAX_VALUE_BYTES = 65536;

    public function authorize(): bool
    {
        return true;
    }

    /** The value is untrimmed and may be empty (see AppServiceProvider): '' clears an option. */
    public function rules(): array
    {
        return [
            'value' => ['present', 'string', new WpCliArgumentLength(self::MAX_VALUE_BYTES, asJson: true)],
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'skip_plugins' => 'sometimes|boolean',
        ];
    }
}
