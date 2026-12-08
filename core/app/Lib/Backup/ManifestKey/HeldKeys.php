<?php

namespace App\Lib\Backup\ManifestKey;

use Illuminate\Http\Request;

/** The fingerprints of the backup keys an engine holds at one moment: read once, when the first is asked for, for the many rows of an answer. */
final class HeldKeys
{
    private const string ATTRIBUTE = 'held_backup_keys';

    /** @var list<string>|null */
    private ?array $fingerprints = null;

    private function __construct(private readonly ManifestKeyring $keys) {}

    public static function of(ManifestKeyring $keys): self
    {
        return new self($keys);
    }

    /** The keys held while $request is answered, shared by every row of its answer. */
    public static function forRequest(Request $request): self
    {
        $held = $request->attributes->get(self::ATTRIBUTE);
        if (! $held instanceof self) {
            $held = self::of(app(ManifestKeyring::class));
            $request->attributes->set(self::ATTRIBUTE, $held);
        }

        return $held;
    }

    public function holds(string $fingerprint): bool
    {
        $this->fingerprints ??= $this->keys->fingerprints();

        return in_array($fingerprint, $this->fingerprints, true);
    }
}
