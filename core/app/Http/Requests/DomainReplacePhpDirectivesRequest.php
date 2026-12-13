<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

class DomainReplacePhpDirectivesRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    /** The body is `settings` alone; a directive name is checked where the stored ones are known (Php). */
    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

    public function rules(): array
    {
        return [
            'settings' => 'array|present',
            // An empty value arrives as null (ConvertEmptyStringsToNull); either one leaves that directive out.
            'settings.*' => 'nullable|string',
        ];
    }
}
