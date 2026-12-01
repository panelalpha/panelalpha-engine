<?php

namespace App\Lib\Backup\ManifestKey;

use InvalidArgumentException;
use SodiumException;

/** The secret values of a manifest.json sealed one by one with a backup key, each bound to its field and its manifest. */
final class ManifestEncryption
{
    public const int SCHEMA_VERSION = 2;

    public const string BLOCK = 'encryption';

    public const string CIPHER = 'xchacha20-poly1305-ietf';

    public const string ENVELOPE = '$encrypted';

    /** What stands for a sealed value where a manifest is shown. */
    public const array SHOWN = ['encrypted' => true];

    private const string PURPOSE = 'panelalpha-backup-manifest';

    private const int PADDING = 32;

    private const int ID_BYTES = 16;

    private const string ID = '~^[A-Za-z0-9+/]{22}==$~D';

    /**
     * @param  array<string, mixed>  $document  a plain manifest
     * @return array<string, mixed> the same manifest with every secret value sealed
     */
    public static function seal(array $document, ManifestKey $key): array
    {
        $document['schema_version'] = self::SCHEMA_VERSION;
        $document[self::BLOCK] = [
            'cipher' => self::CIPHER,
            'key_fingerprint' => $key->fingerprint(),
            'id' => base64_encode(random_bytes(self::ID_BYTES)),
        ];
        foreach (SecretFields::in($document) as $path) {
            $document = SecretFields::withValueAt($document, $path, self::sealed(SecretFields::valueAt($document, $path), $key, self::bound($document, $path)));
        }

        return self::ordered($document);
    }

    /** @param  array<array-key, mixed>  $document */
    public static function isSealed(array $document): bool
    {
        return array_key_exists(self::BLOCK, $document);
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array{cipher: string, key_fingerprint: string, id: string}
     *
     * @throws InvalidArgumentException for an `encryption` this engine does not take
     */
    public static function header(array $document): array
    {
        $block = $document[self::BLOCK] ?? null;
        if (! is_array($block) || ($block['cipher'] ?? null) !== self::CIPHER) {
            throw new InvalidArgumentException('encryption.cipher must be '.self::CIPHER.'.');
        }
        if (! ManifestKey::isFingerprint($block['key_fingerprint'] ?? null)) {
            throw new InvalidArgumentException('encryption.key_fingerprint is not a key fingerprint.');
        }
        if (! is_string($block['id'] ?? null) || preg_match(self::ID, $block['id']) !== 1) {
            throw new InvalidArgumentException('encryption.id is not a manifest id.');
        }

        return ['cipher' => self::CIPHER, 'key_fingerprint' => $block['key_fingerprint'], 'id' => $block['id']];
    }

    /**
     * @param  array<string, mixed>  $document  a sealed manifest
     * @return array<string, mixed> the manifest with its secret values in plain
     *
     * @throws InvalidArgumentException for a value that is not sealed, was changed, or was sealed with another key
     */
    public static function open(array $document, ManifestKey $key): array
    {
        return self::replaced($document, static fn (string $sealed, array $path): mixed => self::opened($sealed, $key, self::bound($document, $path), $path));
    }

    /**
     * @param  array<string, mixed>  $document  a sealed manifest
     * @return array<string, mixed> the manifest with $shown where each sealed value is
     *
     * @throws InvalidArgumentException for a secret value that is not sealed
     */
    public static function without(array $document, mixed $shown): array
    {
        return self::replaced($document, static fn (): mixed => $shown);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  callable(string, list<int|string>): mixed  $with
     * @return array<string, mixed>
     */
    private static function replaced(array $document, callable $with): array
    {
        $replaced = $document;
        foreach (SecretFields::in($document) as $path) {
            $replaced = SecretFields::withValueAt($replaced, $path, $with(self::envelope(SecretFields::valueAt($document, $path), $path), $path));
        }

        return $replaced;
    }

    /** @return array{'$encrypted': string} */
    private static function sealed(mixed $value, ManifestKey $key, string $bound): array
    {
        $plain = sodium_pad(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), self::PADDING);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return [self::ENVELOPE => base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $bound, $nonce, $key->bytes()))];
    }

    /** @param  list<int|string>  $path */
    private static function opened(string $sealed, ManifestKey $key, string $bound, array $path): mixed
    {
        $nonce = substr($sealed, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $padded = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, strlen($nonce)), $bound, $nonce, $key->bytes());
        try {
            return $padded === false
                ? throw new SodiumException('not authentic')
                : json_decode(sodium_unpad($padded, self::PADDING), true, 32, JSON_THROW_ON_ERROR);
        } catch (SodiumException|\JsonException) {
            throw new InvalidArgumentException(SecretFields::label($path).' does not open with the key '.$key->fingerprint()
                .': it was changed after it was written, moved from another place, or sealed with another key.');
        }
    }

    /**
     * @param  list<int|string>  $path
     * @return string the nonce and the ciphertext
     */
    private static function envelope(mixed $value, array $path): string
    {
        $encoded = is_array($value) && array_keys($value) === [self::ENVELOPE] ? $value[self::ENVELOPE] : null;
        $sealed = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($sealed === false || strlen($sealed) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES + self::PADDING) {
            throw new InvalidArgumentException(SecretFields::label($path).' is not sealed, in a manifest that says its secret values are.');
        }

        return $sealed;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<int|string>  $path
     */
    private static function bound(array $document, array $path): string
    {
        $header = self::header($document);
        $backup = is_array($document['backup'] ?? null) ? $document['backup'] : [];
        $project = is_array($document['project'] ?? null) ? $document['project'] : [];

        return json_encode([
            self::PURPOSE,
            self::SCHEMA_VERSION,
            $header['cipher'],
            $header['key_fingerprint'],
            $header['id'],
            $project['username'] ?? null,
            $backup['kind'] ?? null,
            $backup['id'] ?? null,
            $backup['created_at'] ?? null,
            array_map(strval(...), $path),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed> with `encryption` right after `schema_version`
     */
    private static function ordered(array $document): array
    {
        $head = ['schema_version' => $document['schema_version'], self::BLOCK => $document[self::BLOCK]];

        return [...$head, ...array_diff_key($document, $head)];
    }
}
