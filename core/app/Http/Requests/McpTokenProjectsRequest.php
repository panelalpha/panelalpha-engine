<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesTokenLists;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class McpTokenProjectsRequest extends FormRequest
{
    use ValidatesTokenLists;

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
            'projects' => ['present', 'array', 'max:'.self::MAX_PROJECTS],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [$this->checkProjects(...)];
    }
}
