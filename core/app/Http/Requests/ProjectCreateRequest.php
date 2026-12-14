<?php

namespace App\Http\Requests;

use App\Lib\Backup\Stored\ProjectBackupRestore;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Project\Create\CreateBody;
use App\Lib\Project\Create\CreateFields;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\Create\ProjectSpec;
use App\Lib\Project\Create\SourceSpec;
use App\Lib\Project\NewProjectRules;
use Illuminate\Contracts\Validation\Validator;

/**
 * The flat body is validated as POST /users validates it; the typed body's shape by {@see CreateBody}, its
 * values by the same flat rules, and each refusal named by the field the caller sent.
 */
class ProjectCreateRequest extends UserStoreRequest
{
    /** The typed body; null when the caller sent the flat one. */
    private ?CreateBody $body = null;

    /** No body at all is refused before the shape is read: it has no keys, so CreateShape took it for the typed `{}`. */
    protected function prepareForValidation(): void
    {
        $this->refuseMissingBody();
        if (! CreateShape::isTyped($this->all())) {
            parent::prepareForValidation();

            return;
        }

        $this->body = CreateBody::forCreate($this->all());
        $this->body->assertWellFormed();
        $flat = [...$this->body->flat(), ...$this->storedRuntime()];
        [$changes] = NewProjectRules::normalised($flat, $this->hostMemory());
        $this->replace(array_replace($flat, $changes));
    }

    /**
     * A template or a backup in a store decides the new project's kind, so its limits are checked as that kind takes them.
     *
     * @return array<string, ?string>
     */
    private function storedRuntime(): array
    {
        $source = $this->body?->source();
        if ($source === null || ! in_array($source->type, CreateShape::STORED_SOURCE_TYPES, true)) {
            return [];
        }

        return ['template' => self::stored($source)->manifest->runsInContainers() ? CreateShape::templateFor(CreateShape::RUNTIME_CONTAINER) : null];
    }

    private static function stored(SourceSpec $source): StoredBackup
    {
        if ($source->type === CreateShape::SOURCE_BACKUP) {
            return app(ProjectBackupRestore::class)->resolve($source->templateContainer(), $source->backupProject(), $source->backupId());
        }

        return app(TemplateRestore::class)->resolve($source->templateContainer(), $source->templateName(), $source->templateWordpress())[0];
    }

    /** The typed body's build was already checked against its source by {@see CreateBody}. */
    protected function passedValidation(): void
    {
        if ($this->body === null) {
            parent::passedValidation();
        }
    }

    public function rules(): array
    {
        return $this->body === null
            ? parent::rules()
            : NewProjectRules::rules('name', $this->input('domain'), NewProjectRules::createsContainer($this->all()), $this->body->source()->deployKey() !== null, $this->input('tunnel'), $this->hostMemory());
    }

    public function nameField(): string
    {
        return $this->body === null ? parent::nameField() : 'name';
    }

    public function attributes(): array
    {
        return $this->body === null
            ? parent::attributes()
            : ['username' => 'name', 'domain' => 'domain.name'] + CreateShape::LEGACY_FIELDS;
    }

    protected function failedValidation(Validator $validator): void
    {
        if ($this->body === null) {
            parent::failedValidation($validator);

            return;
        }

        CreateFields::answering(fn () => parent::failedValidation($validator));
    }

    public function spec(): ProjectSpec
    {
        $input = $this->newProjectInput($this->nameField(), $this->body?->source()->deployKey());

        return $this->body === null ? ProjectSpec::flat($input) : new ProjectSpec($input, $this->body->source());
    }
}
