<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\ReportsProblems;
use App\Lib\Backup\Template\TemplateName;
use App\Models\BackupContainer;
use Illuminate\Foundation\Http\FormRequest;

/** POST /projects/{username}/templates: the store the template is written into, and its name there. */
class TemplateCreateRequest extends FormRequest
{
    use ReportsProblems;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_int($this->input('container'))) {
            $this->merge(['container' => (string) $this->input('container')]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'container' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:64'],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    protected function expectations(): array
    {
        return [
            'container' => ['expected' => 'the id or name of a backup container', 'examples' => ['1', 'offsite']],
            'name' => ['expected' => '1-64 lowercase letters, digits, - and _, starting and ending with a letter or a digit', 'examples' => ['wp-shop', 'starter_1']],
        ];
    }

    /** @throws ProblemException 422 `container_not_found` */
    public function backupContainer(): BackupContainer
    {
        return BackupContainer::findByIdOrName((string) $this->validated('container'))
            ?? throw ProblemException::one('container', 'container_not_found', 'Backup container not found');
    }

    /** @throws ProblemException 422 `template_name_invalid` */
    public function templateName(): string
    {
        return TemplateName::assertValid((string) $this->validated('name'));
    }
}
