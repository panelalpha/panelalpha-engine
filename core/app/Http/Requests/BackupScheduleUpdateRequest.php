<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Http\Requests\Concerns\RefusesUnknownFields;
use App\Http\Requests\Concerns\ResolvesBackupContainer;
use Illuminate\Foundation\Http\FormRequest;

/** A field the schedule does not have is refused rather than dropped: a misspelt `keep_last` would keep the old retention. */
class BackupScheduleUpdateRequest extends FormRequest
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
            'cron' => ['required', 'string', 'max:255'],
            'keep_last' => ['sometimes', self::notABoolean(), 'integer', 'min:1', 'max:365'],
            'files' => ['sometimes', 'boolean'],
            'databases' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** The integer rule takes true as 1, which keepLast() would then read as the default. */
    private static function notABoolean(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_bool($value)) {
                $fail('keep_last must be a number of backups from 1 to 365, not true or false.');
            }
        };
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
