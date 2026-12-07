<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @method array{file: string} validated($key = null, $default = null)
 */
class MysqlDatabaseImportRequest extends FormRequest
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
            'file' => 'required|string',
        ];
    }

    /**
     * The regular file inside the project home the dump lands on, links followed as the account sees them.
     * Asked for after the project, database and busy checks, so those still answer 404 and 409 first.
     */
    public function dumpFile(User $user): string
    {
        $file = $this->validated()['file'];
        $files = $user->project()->fileManager();
        try {
            $path = $files->resolvePath($file);
        } catch (ValidationException) {
            $path = null;
        }

        $real = $path !== null && $files->isFile($path) ? $files->resolvedFile($path) : null;
        if ($real === null || ! Str::startsWith($real, rtrim($files->homeDirPath(), '/').'/')) {
            throw ProblemException::one('file', 'file_not_found', "No regular file at '{$file}' inside the project home.");
        }

        return $real;
    }
}
