<?php

namespace App\Http\Requests;

use App\Lib\HttpAcmeChallengeStore;
use Illuminate\Foundation\Http\FormRequest;

class HttpAcmeChallengeStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `content` is counted in bytes, as the store limits the file; `max` would count characters.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'token' => 'string|required|regex:'.HttpAcmeChallengeStore::TOKEN_PATTERN.'|max:255',
            'content' => ['string', 'required', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > HttpAcmeChallengeStore::MAX_CONTENT_LENGTH) {
                    $fail('The :attribute must not be greater than '.HttpAcmeChallengeStore::MAX_CONTENT_LENGTH.' bytes.');
                }
            }],
        ];
    }
}
