<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\ResolvesBackupContainer;
use Illuminate\Foundation\Http\FormRequest;

class BackupScheduleUpdateRequest extends FormRequest
{
    use ResolvesBackupContainer;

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
            'cron' => ['required', 'string', 'max:255'],
            'keep_last' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'files' => ['sometimes', 'boolean'],
            'databases' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    public function cron(): string
    {
        return (string) $this->validated('cron');
    }

    public function keepLast(): int
    {
        $value = $this->validated('keep_last');

        return is_numeric($value) ? (int) $value : 7;
    }

    /**
     * @return array{files: bool, databases: bool}
     *
     * @throws ProblemException 422 `nothing_to_back_up` when neither is selected, as a manual backup is refused
     */
    public function contents(): array
    {
        $contents = [
            'files' => $this->boolean('files', true),
            'databases' => $this->boolean('databases', true),
        ];
        if (! $contents['files'] && ! $contents['databases']) {
            throw ProblemException::one('files', 'nothing_to_back_up', 'Choose files or databases to back up.');
        }

        return $contents;
    }

    public function enabled(): bool
    {
        return $this->boolean('enabled', true);
    }
}
