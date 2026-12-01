<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPgsqlName;
use App\System\Services\Pgsql\NameLimits;
use Illuminate\Foundation\Http\FormRequest;

class PgsqlDatabaseRenameRequest extends FormRequest
{
    use ValidatesPgsqlName;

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
            'name' => $this->mysqlNameRule(NameLimits::DATABASE),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->pgsqlNameMessages('Database name', NameLimits::DATABASE);
    }
}
