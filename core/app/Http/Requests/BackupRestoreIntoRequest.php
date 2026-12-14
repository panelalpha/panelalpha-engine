<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\LowercasesInput;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\Create\CreateFields;
use App\Lib\Project\Create\CreateLimits;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\NewProjectRules;
use App\Models\User;
use App\Rules\DomainName;
use App\Rules\ProjectName;
use App\System\Projects;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A backup restored into a project that does not exist yet: the new project's name, and optionally its main domain,
 * its email, and its `limits` and `settings` as POST /projects takes them, typed or flat. Any other field is refused
 * rather than dropped: a misspelt limit would make the new project without it.
 */
class BackupRestoreIntoRequest extends FormRequest
{
    use LowercasesInput;
    use RefusesUnknownFields;
    use ReportsProblems {
        failedValidation as reportProblems;
    }

    /** The limits came as `limits` and `settings` objects, so a refusal names them that way. */
    private bool $typedLimits = false;

    private ?HostMemory $hostMemory = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
        $this->lowercaseInput('new_username', 'domain');

        $this->typedLimits = CreateLimits::isTyped($this->all());
        $limits = CreateLimits::flat($this->all());
        [$changes] = NewProjectRules::normalised($limits, $this->hostMemory());
        $this->merge(array_replace($limits, $changes));
    }

    public function rules(): array
    {
        return [
            'new_username' => ['required', 'string', new ProjectName('new_username')],
            'domain' => ['sometimes', 'nullable', 'string', 'regex:'.DomainName::REGEX],
            'email' => ['sometimes', 'nullable', 'email'],
            ...CreateLimits::rules($this->hostMemory(), $this->restoresContainer()),
        ];
    }

    protected function bodyFields(): array
    {
        return ['new_username', 'domain', 'email', ...CreateLimits::bodyFields()];
    }

    /**
     * The new project is of the source's kind, so its limits are checked as that kind's: a PHP hosting project may
     * have less memory than a container project, which runs its own Docker daemon. A source that does not exist is
     * answered with 404 by the controller.
     */
    protected function restoresContainer(): bool
    {
        $username = $this->route('username');
        $source = is_string($username) ? User::findByUsername($username) : null;

        return $source === null || Projects::isDind($source);
    }

    public function attributes(): array
    {
        return $this->typedLimits ? CreateLimits::typedFields() : [];
    }

    protected function failedValidation(Validator $validator): void
    {
        $this->answering(fn () => $this->reportProblems($validator));
    }

    protected function expectations(): array
    {
        return NewProjectRules::expectations();
    }

    /**
     * Run $work, naming a refused limit or setting as the caller sent it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function answering(callable $work): mixed
    {
        return CreateFields::answering($work, $this->limitField(...));
    }

    /** The create the new project goes through, with the name it was sent under; its kind is the source's. */
    public function newProjectInput(): NewProjectInput
    {
        $params = array_filter(
            $this->validated(),
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );
        $params['username'] = $params['new_username'];
        unset($params['new_username']);

        return new NewProjectInput($params, 'new_username');
    }

    private function limitField(string $field): string
    {
        return $this->typedLimits ? CreateLimits::typedField($field) : $field;
    }

    private function hostMemory(): HostMemory
    {
        return $this->hostMemory ??= HostMemoryProbe::current();
    }
}
