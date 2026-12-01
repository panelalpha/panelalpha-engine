<?php

namespace Tests\Support;

use App\Lib\Backup\ManifestKey\ManifestKey;
use App\Lib\Backup\ManifestKey\ManifestKeyring;

/** Backup keys held in memory: no settings table is read. */
final class FixedManifestKeys extends ManifestKeyring
{
    /** @var array<string, ManifestKey> */
    private array $held = [];

    public function __construct(private ?ManifestKey $current = null, ManifestKey ...$earlier)
    {
        foreach ([...$earlier, ...($current === null ? [] : [$current])] as $key) {
            $this->held[$key->fingerprint()] = $key;
        }
    }

    /** The key made of $byte and its 31 successors, a different one for each $byte. */
    public static function key(int $byte): ManifestKey
    {
        return ManifestKey::fromBase64(base64_encode(implode('', array_map(static fn (int $i): string => chr(($byte + $i) % 256), range(0, 31)))));
    }

    public function current(): ?ManifestKey
    {
        return $this->current;
    }

    public function find(string $fingerprint): ?ManifestKey
    {
        return $this->held[$fingerprint] ?? null;
    }
}
