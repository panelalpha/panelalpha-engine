<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RefusesUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * DELETE /projects/{username}. `keep_backups` comes in the query (as an MCP tool sends it) or in a JSON body, and the
 * query spells a boolean `true`/`false` as often as `1`/`0`. Any other field is refused before anything is deleted, so
 * a misspelled `keep_backup` cannot delete the backups.
 */
class ProjectDeleteRequest extends FormRequest
{
    use RefusesUnknownFields;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseUnknownFields();
        $value = $this->input('keep_backups');
        if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
            $this->merge(['keep_backups' => strtolower($value) === 'true']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'keep_backups' => ['sometimes', 'boolean'],
        ];
    }

    public function keepBackups(): bool
    {
        return filter_var($this->validated('keep_backups', false), FILTER_VALIDATE_BOOL);
    }
}
