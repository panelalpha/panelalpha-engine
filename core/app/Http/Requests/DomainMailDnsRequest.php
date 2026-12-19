<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use Illuminate\Foundation\Http\FormRequest;

class DomainMailDnsRequest extends FormRequest
{
    private bool $checked = false;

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
            'dkim_selector' => ['sometimes', 'nullable', 'string', 'max:63', 'regex:/^[a-z0-9_]([a-z0-9_-]*[a-z0-9])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9])?)*$/iD'],
        ];
    }

    public function dkimSelector(): ?string
    {
        $selector = $this->validated('dkim_selector');

        return is_string($selector) && $selector !== '' ? strtolower($selector) : null;
    }

    public function checked(): bool
    {
        return $this->checked;
    }

    /**
     * Only the query's `check` counts: boolean() would read a JSON body over it.
     *
     * @throws ProblemException check_boolean
     */
    protected function passedValidation(): void
    {
        $check = $this->query('check');
        $checked = $check === null ? false : (is_string($check) ? filter_var($check, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);
        if ($checked === null) {
            throw ProblemException::one('check', 'check_boolean', 'The check field must be true or false.');
        }
        $this->checked = $checked;
    }
}
