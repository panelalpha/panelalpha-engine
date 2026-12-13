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
        self::refuseCompressed($file, $real);

        return $real;
    }

    public const COMPRESSED_DUMP = 'compressed_dump';

    /** The endings of the compressed files a dump is shipped in, the engine's own export (`.sql.gz`) among them. */
    private const COMPRESSED_ENDING = '/\.(gz|tgz|zip|bz2|xz|zst)$/i';

    /**
     * The import feeds the file to the MySQL client as SQL text: a compressed dump was queued, then failed the task
     * on MySQL's syntax error, which quotes its bytes, and the client was told nothing about why.
     */
    private static function refuseCompressed(string $file, string $real): void
    {
        if (preg_match(self::COMPRESSED_ENDING, $real, $ending) !== 1) {
            return;
        }

        throw ProblemException::one(
            'file',
            self::COMPRESSED_DUMP,
            "'{$file}' is a compressed file (.".strtolower($ending[1]).'), not a plain SQL dump: unpack it and import '
                .'the .sql file inside. Nothing was imported.',
        );
    }
}
