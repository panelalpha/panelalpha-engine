<?php

namespace App\Http\Requests;

use App\Lib\Backup\ManifestKey\ManifestKey;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

class BackupKeySetRequest extends FormRequest
{
    public const string FIELD = 'encryption_key';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            self::FIELD => ['required', 'string', self::isKey(...)],
        ];
    }

    public function key(): ManifestKey
    {
        return ManifestKey::fromBase64((string) $this->validated(self::FIELD));
    }

    private static function isKey(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            ManifestKey::fromBase64(is_string($value) ? $value : '');
        } catch (InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
    }
}
