<?php

namespace App\Http\Requests\Files;

use Illuminate\Foundation\Http\FormRequest;

class PutContentsRequest extends FormRequest
{
    /**
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules()
    {
        return [
            'path' => 'string|required',
            // An empty file is a file: "" is kept as sent, so only a missing or non-string value is refused.
            'contents' => 'present|string',
        ];
    }
}
