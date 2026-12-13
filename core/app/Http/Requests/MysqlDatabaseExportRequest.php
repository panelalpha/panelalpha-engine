<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * @method array{table?: string} validated($key = null, $default = null)
 */
class MysqlDatabaseExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The table grammar every dump of this engine accepts. Not nullable: a blank name arrives as null, and null
     * dumped every table of the database.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'table' => ['sometimes', 'filled', 'string', 'max:64', 'regex:/^[A-Za-z0-9_$]+$/D'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'table.filled' => 'table names no table: send the name of one table, or leave table out to export every table.',
        ];
    }

    /** The one table to dump; null dumps every table. */
    public function table(): ?string
    {
        return $this->validated()['table'] ?? null;
    }
}
