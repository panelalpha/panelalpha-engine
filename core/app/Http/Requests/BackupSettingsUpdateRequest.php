<?php

namespace App\Http\Requests;

use App\Lib\Backup\ArchivePriority;
use App\Lib\Backup\KeptBackupRetention;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BackupSettingsUpdateRequest extends FormRequest
{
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
            'nice' => [
                'sometimes',
                'nullable',
                'integer',
                self::notABoolean(),
                'between:'.ArchivePriority::NICE_MIN.','.ArchivePriority::NICE_MAX,
            ],
            'ionice_class' => [
                'sometimes',
                'nullable',
                'integer',
                self::notABoolean(),
                Rule::in(ArchivePriority::IONICE_CLASSES),
            ],
            'deleted_project_backup_days' => [
                'sometimes',
                'nullable',
                'integer',
                self::notABoolean(),
                'between:0,'.KeptBackupRetention::MAX_DAYS,
            ],
        ];
    }

    /**
     * The integer rule takes `true` as 1 (`nice: true` stored the highest priority), while 3.7 and
     * [1] are refused: a JSON boolean is no number either.
     */
    private static function notABoolean(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_bool($value)) {
                $fail("The {$attribute} field must be an integer.");
            }
        };
    }

    /** Whether the request sets the retention of kept backups, and to what: null puts `.env-core` or the default back. */
    public function setsDeletedProjectBackupDays(): bool
    {
        return $this->has('deleted_project_backup_days');
    }

    public function deletedProjectBackupDays(): ?int
    {
        $value = $this->validated('deleted_project_backup_days');

        return $value === null ? null : (int) $value;
    }

    /**
     * The whole setting after the change: a field the request leaves out keeps
     * the value it has, and an explicit null switches that half off.
     *
     * @return array{nice: ?int, ionice_class: ?int}
     */
    public function merged(ArchivePriority $current): array
    {
        $values = $current->toArray();

        foreach (array_keys($values) as $field) {
            if ($this->has($field)) {
                $value = $this->validated($field);
                $values[$field] = $value === null ? null : (int) $value;
            }
        }

        return $values;
    }
}
