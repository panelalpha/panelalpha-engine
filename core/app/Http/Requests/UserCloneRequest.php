<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\LowercasesInput;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Models\User;
use App\Rules\DomainName;
use App\Rules\NoNulByte;
use App\System;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UserCloneRequest extends FormRequest
{
    use LowercasesInput;
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
        $this->lowercaseInput('domain', 'new_username');
    }

    public function rules(): array
    {
        return [
            'new_username' => ['sometimes', 'nullable', 'string', 'alpha_num:ascii', 'regex:/^[a-z]{1}/', 'lowercase', 'between:3,15', new NoNulByte],
            'domain' => ['sometimes', 'nullable', 'string', 'regex:'.DomainName::REGEX, new NoNulByte],
            'copy_databases' => 'sometimes|nullable|boolean',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $source = $validator->errors()->isEmpty() ? $this->sourceProject() : null;
            if ($source === null) {
                return;
            }

            $problems = app(System::class)->projects()->wordPressCopyProblems($source, $this->copiesDatabases());
            if ($problems !== []) {
                throw ProblemException::of($problems);
            }
        });
    }

    /** Null, as the API documents it, is the default: the databases are copied. */
    private function copiesDatabases(): bool
    {
        return $this->input('copy_databases') === null || $this->boolean('copy_databases');
    }

    private function sourceProject(): ?User
    {
        $username = $this->route('username');

        return is_string($username) && $username !== '' ? User::findByUsername($username) : null;
    }
}
