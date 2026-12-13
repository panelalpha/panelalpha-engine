<?php

namespace App\Http\Requests\Files;

use Illuminate\Foundation\Http\FormRequest;

class MkdirRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        return [
            'path' => 'string|required',
            // One entry made inside path, as the panel's file manager sends it: a folder part or a dot entry
            // would make a folder somewhere other than the one named.
            'name' => ['sometimes', 'string', 'min:1', 'max:255', 'not_regex:#[/\\\\\x00]#', 'not_in:.,..'],
            'parents' => 'boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages()
    {
        return [
            'name.*' => 'Invalid file name.',
        ];
    }

    /** The folder to make: path, or name inside it. */
    public function folder(): string
    {
        /** @var array{path: string, name?: string} $params */
        $params = $this->validated();
        if (! isset($params['name'])) {
            return $params['path'];
        }

        return rtrim($params['path'], '/').'/'.$params['name'];
    }
}
