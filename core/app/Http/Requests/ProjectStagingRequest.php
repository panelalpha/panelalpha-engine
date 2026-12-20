<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Middleware\EnsureProjectNotSuspended;
use App\Http\Requests\Concerns\LowercasesInput;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Models\User;
use App\Rules\DomainName;
use App\Rules\NoNulByte;
use App\System;
use App\System\Projects;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * An unknown field is refused, as the clone refuses it: dropped, a misspelt `copy_databases: false` copied the databases.
 */
class ProjectStagingRequest extends FormRequest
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
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $source = $this->sourceProject();
            if ($source === null) {
                return;
            }
            if ($source->isSuspended()) {
                throw ProblemException::conflict('project', EnsureProjectNotSuspended::CODE, Projects::suspendedStagingSource($source));
            }

            $problems = [
                ...self::createProblems($source, $this->requestedMysqlPrefix()),
                ...app(System::class)->projects()->wordPressCopyProblems($source, $this->copiesDatabases()),
            ];
            if ($problems !== []) {
                throw ProblemException::of($problems);
            }
        });
    }

    /** The prefix the requested (never the generated) destination would give its MySQL objects. */
    private function requestedMysqlPrefix(): ?string
    {
        $newUsername = $this->input('new_username');

        return is_string($newUsername) && $newUsername !== '' ? $newUsername.'_' : null;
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

    public static function assertCanCreate(User $source, ?string $destPrefix = null): void
    {
        Projects::assertCanCreate($source, $destPrefix);
    }

    /**
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function createProblems(User $source, ?string $destPrefix = null): array
    {
        return Projects::createProblems($source, $destPrefix);
    }
}
