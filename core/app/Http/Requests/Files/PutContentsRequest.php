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
     * An empty file is a file: only a missing or non-string `contents` is refused.
     *
     * @return array<string, string>
     */
    public function rules()
    {
        return [
            'path' => 'string|required',
            'contents' => 'present|string',
        ];
    }
}
