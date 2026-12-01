<?php

namespace App\Http\Requests;

use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Vault\RequestVault;
use App\Models\SecretVaultEntry;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

class BackupKeySetRequest extends FormRequest
{
    public const string FIELD = 'encryption_key';

    public const string CURRENT = 'current';

    public function authorize(): bool
    {
        return true;
    }

    /** A `vault:<key>` is read before the rules run, so they judge the key and not the reference. */
    protected function prepareForValidation(): void
    {
        $value = $this->input(self::FIELD);
        if (RequestVault::isReference($value)) {
            $this->merge([self::FIELD => self::fromVault((string) $value)]);
        }
    }

    /** The key a global vault entry made for this field holds, as it was pasted bar the whitespace around it. */
    public static function fromVault(string $reference): string
    {
        return trim((string) RequestVault::resolveGlobal(self::FIELD, $reference, SecretVaultEntry::TYPE_ENCRYPTION_KEY));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            self::FIELD => ['required', 'string', self::isKey(...)],
            self::CURRENT => ['sometimes', 'boolean'],
        ];
    }

    /** Whether the key becomes the one manifests are sealed with; false holds it for reading only. */
    public function becomesCurrent(): bool
    {
        return $this->boolean(self::CURRENT, true);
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
