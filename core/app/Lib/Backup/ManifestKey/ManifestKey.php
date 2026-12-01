<?php

namespace App\Lib\Backup\ManifestKey;

use InvalidArgumentException;
use SensitiveParameter;

/** A backup key: 32 random bytes sent as standard base64, named by the first 16 hex characters of their SHA-256. */
final readonly class ManifestKey
{
    public const int BYTES = 32;

    public const int ENCODED_LENGTH = 44;

    public const int FINGERPRINT_LENGTH = 16;

    public const string FINGERPRINT = '/^[0-9a-f]{16}$/D';

    private function __construct(#[SensitiveParameter] private string $bytes) {}

    /** @throws InvalidArgumentException unless $encoded is the canonical base64 of 32 bytes that are not all the same */
    public static function fromBase64(#[SensitiveParameter] string $encoded): self
    {
        $bytes = strlen($encoded) === self::ENCODED_LENGTH ? base64_decode($encoded, true) : false;
        if ($bytes === false || strlen($bytes) !== self::BYTES || ! hash_equals(base64_encode($bytes), $encoded)) {
            throw new InvalidArgumentException('The key must be 32 bytes in standard base64 (44 characters, padded).');
        }
        if (count(array_unique(str_split($bytes))) < 2) {
            throw new InvalidArgumentException('The key must be 32 random bytes, not one byte repeated.');
        }

        return new self($bytes);
    }

    public static function isFingerprint(mixed $value): bool
    {
        return is_string($value) && preg_match(self::FINGERPRINT, $value) === 1;
    }

    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->bytes), 0, self::FINGERPRINT_LENGTH);
    }

    public function bytes(): string
    {
        return $this->bytes;
    }

    public function encoded(): string
    {
        return base64_encode($this->bytes);
    }

    /** @return array{fingerprint: string} what a dump shows of it */
    public function __debugInfo(): array
    {
        return ['fingerprint' => $this->fingerprint()];
    }
}
