<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{
 *   args: list<string>,
 *   path?: string|null,
 *   service?: string|null
 * } validated($key = null, $default = null)
 */
class WpCliCommandRunRequest extends FormRequest
{
    /**
     * Linux takes no single argument past 128 KiB and only so much of them together: a longer one failed at the exec,
     * and the 422 repeated the engine's whole command line three times, the broker's argv, the account's uid:gid and
     * memory limit included. A 100 KiB argument ran.
     */
    public const MAX_ARGUMENT_BYTES = 102400;

    public const MAX_ARGUMENTS_BYTES = 1048576;

    public function rules(): array
    {
        return [
            'args' => ['required', 'array', static function (string $attribute, mixed $value, \Closure $fail): void {
                $bytes = is_array($value) ? array_sum(array_map(static fn (mixed $arg): int => is_string($arg) ? strlen($arg) : 0, $value)) : 0;
                if ($bytes > self::MAX_ARGUMENTS_BYTES) {
                    $fail('The arguments are too long: at most '.self::MAX_ARGUMENTS_BYTES.' bytes together.');
                }
            }],
            'args.*' => ['string', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > self::MAX_ARGUMENT_BYTES) {
                    $fail('The argument is too long: at most '.self::MAX_ARGUMENT_BYTES.' bytes.');
                }
            }],
            'path' => 'sometimes|nullable|string',
            'service' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
        ];
    }
}
