<?php

namespace App\Lib\Backup\ManifestKey;

use InvalidArgumentException;

/** A manifest.json with sealed secret values as one engine reads it: opened with a key it holds, or left sealed without it. */
final readonly class SealedManifest
{
    /**
     * @param  array<string, mixed>  $read  the manifest with its secret values in plain, or null in their place when it stays sealed
     * @param  array<string, mixed>  $shown  the manifest with {@see ManifestEncryption::SHOWN} in their place
     */
    private function __construct(
        public array $read,
        public array $shown,
        public string $fingerprint,
        public bool $readable,
    ) {}

    /**
     * @param  array<string, mixed>  $document
     *
     * @throws InvalidArgumentException for an `encryption` this engine does not take, or a value that does not open
     */
    public static function read(array $document, ?ManifestKeyring $keys): self
    {
        $fingerprint = ManifestEncryption::header($document)['key_fingerprint'];
        $key = $keys?->find($fingerprint);
        $shown = ManifestEncryption::without($document, ManifestEncryption::SHOWN);

        return $key === null
            ? new self(ManifestEncryption::without($document, null), $shown, $fingerprint, false)
            : new self(ManifestEncryption::open($document, $key), $shown, $fingerprint, true);
    }

    /** @return array{cipher: string, key_fingerprint: string, readable: bool} */
    public function describe(): array
    {
        return ['cipher' => ManifestEncryption::CIPHER, 'key_fingerprint' => $this->fingerprint, 'readable' => $this->readable];
    }
}
