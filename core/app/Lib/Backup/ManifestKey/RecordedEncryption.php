<?php

namespace App\Lib\Backup\ManifestKey;

use App\Models\Backup;

/**
 * How a backup's manifest was written, from what the engine recorded on the backup's row when it wrote it: no manifest
 * is read. A backup written before that was recorded answers {@see NOT_RECORDED}, which is neither plain nor sealed.
 */
final class RecordedEncryption
{
    /** In place of `encryption` for a backup that has a manifest whose sealing this engine did not record. */
    public const array NOT_RECORDED = ['recorded' => false];

    /** @return array{sealed: false}|array{sealed: true, cipher: string, key_fingerprint: string} what a backup's row keeps */
    public static function record(?string $fingerprint): array
    {
        return $fingerprint === null
            ? ['sealed' => false]
            : ['sealed' => true, 'cipher' => ManifestEncryption::CIPHER, 'key_fingerprint' => $fingerprint];
    }

    /**
     * Null for plain secret values and for a backup with no manifest; else the cipher, the key and whether it is held now.
     *
     * @return array{cipher: string, key_fingerprint: string, readable: bool}|array{recorded: false}|null
     */
    public static function of(Backup $backup, HeldKeys $held): ?array
    {
        $recorded = $backup->manifest_encryption;
        if ($recorded === null) {
            return $backup->manifestItem() === null ? null : self::NOT_RECORDED;
        }
        $fingerprint = $recorded['key_fingerprint'] ?? null;
        if (! $recorded['sealed'] || $fingerprint === null) {
            return null;
        }

        return [
            'cipher' => $recorded['cipher'] ?? ManifestEncryption::CIPHER,
            'key_fingerprint' => $fingerprint,
            'readable' => $held->holds($fingerprint),
        ];
    }

    /** How a table names it: `-` for plain, the fingerprint, or that it was not recorded. */
    public static function label(Backup $backup, HeldKeys $held): string
    {
        $encryption = self::of($backup, $held);
        if ($encryption === null) {
            return '-';
        }
        if (! isset($encryption['key_fingerprint'])) {
            return 'not recorded';
        }

        return $encryption['key_fingerprint'].($encryption['readable'] ? '' : ' (not held)');
    }
}
