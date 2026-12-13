<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ResolvesBackupContainer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A field the backup does not have is refused: a `contents` or `container_id` sent for what it seems to choose was
 * dropped, and a full backup into the default store taken instead.
 */
class BackupStoreRequest extends FormRequest
{
    use RefusesUnknownFields;
    use ResolvesBackupContainer;

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
    }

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
            'container' => ['sometimes', 'nullable', 'string'],
            'files' => ['sometimes', 'boolean'],
            'databases' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array{files: bool, databases: bool}
     */
    public function contents(): array
    {
        return [
            'files' => $this->boolean('files', true),
            'databases' => $this->boolean('databases', true),
        ];
    }

    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
