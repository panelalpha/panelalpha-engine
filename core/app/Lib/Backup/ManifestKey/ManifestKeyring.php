<?php

namespace App\Lib\Backup\ManifestKey;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The backup keys this engine holds, sealed with its APP_KEY in one settings row: the current one and the earlier ones kept for reading. */
class ManifestKeyring
{
    public const string SETTING = 'backup_manifest_keys';

    /** The current key and the earlier ones together. */
    public const int MAX_KEYS = 16;

    /** @throws ManifestKeysUnreadable when the stored keys do not open, so nothing is written plain by mistake */
    public function current(): ?ManifestKey
    {
        $stored = $this->stored();

        return $stored['current'] === null ? null : $this->keyOf($stored, $stored['current']);
    }

    /** The key with $fingerprint, current or earlier; null when this engine does not hold it or cannot read its keys. */
    public function find(string $fingerprint): ?ManifestKey
    {
        try {
            return $this->keyOf($this->stored(), $fingerprint);
        } catch (ManifestKeysUnreadable) {
            return null;
        }
    }

    /** @throws TooManyManifestKeys when $key would be one more than {@see MAX_KEYS}; else it is current and the one it replaces is kept */
    public function set(ManifestKey $key): void
    {
        $this->change(static function (array $stored) use ($key): array {
            $stored = self::holding($stored, $key);
            $stored['current'] = $key->fingerprint();

            return $stored;
        });
    }

    /**
     * Holds $key for reading only: the current key, and so what manifests are sealed with, stays as it is, none when
     * there is none. A key already held, current or earlier, is left as it is.
     *
     * @throws TooManyManifestKeys when $key would be one more than {@see MAX_KEYS}
     */
    public function keep(ManifestKey $key): void
    {
        $this->change(static fn (array $stored): array => self::holding($stored, $key));
    }

    /** Removes the key with $fingerprint; removing the current one leaves none current. False when it is not held or the keys cannot be read. */
    public function forget(string $fingerprint): bool
    {
        try {
            $held = isset($this->stored()['keys'][$fingerprint]);
        } catch (ManifestKeysUnreadable) {
            return false;
        }
        $this->change(static function (array $stored) use ($fingerprint): array {
            unset($stored['keys'][$fingerprint]);
            $stored['current'] = $stored['current'] === $fingerprint ? null : $stored['current'];

            return $stored;
        });

        return $held;
    }

    /** @return list<string> the fingerprint of every key held, current and earlier; none when the keys cannot be read */
    public function fingerprints(): array
    {
        $held = $this->describe();

        return array_values(array_filter([$held['fingerprint'], ...array_column($held['earlier'], 'fingerprint')]));
    }

    /** @return array{fingerprint: ?string, set_at: ?string, earlier: list<array{fingerprint: string, set_at: ?string}>, unreadable: bool} never a key */
    public function describe(): array
    {
        try {
            $stored = $this->stored();
        } catch (ManifestKeysUnreadable) {
            return ['fingerprint' => null, 'set_at' => null, 'earlier' => [], 'unreadable' => true];
        }
        $current = $stored['current'];
        $earlier = [];
        foreach (array_diff_key($stored['keys'], [(string) $current => true]) as $fingerprint => $entry) {
            $earlier[] = ['fingerprint' => (string) $fingerprint, 'set_at' => $entry['set_at']];
        }

        return [
            'fingerprint' => $current,
            'set_at' => $current === null ? null : $stored['keys'][$current]['set_at'],
            'earlier' => $earlier,
            'unreadable' => false,
        ];
    }

    /**
     * @param  array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>}  $stored
     * @return array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>} $stored with $key among its keys
     *
     * @throws TooManyManifestKeys
     */
    private static function holding(array $stored, ManifestKey $key): array
    {
        $fingerprint = $key->fingerprint();
        if (! isset($stored['keys'][$fingerprint]) && count($stored['keys']) >= self::MAX_KEYS) {
            throw new TooManyManifestKeys;
        }
        $stored['keys'][$fingerprint] ??= ['key' => $key->encoded(), 'set_at' => now()->toIso8601ZuluString()];

        return $stored;
    }

    /** @param  callable(array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>}): array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>}  $change */
    private function change(callable $change): void
    {
        DB::transaction(function () use ($change): void {
            Setting::query()->where('name', self::SETTING)->lockForUpdate()->first();
            try {
                $stored = $this->stored();
            } catch (ManifestKeysUnreadable) {
                $stored = self::none();
            }
            $changed = $change($stored);
            if ($changed['keys'] === []) {
                Setting::forget(self::SETTING);

                return;
            }
            Setting::set(self::SETTING, Crypt::encryptString(json_encode($changed, JSON_THROW_ON_ERROR)));
        });
    }

    /**
     * @return array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>}
     *
     * @throws ManifestKeysUnreadable
     */
    private function stored(): array
    {
        $sealed = Setting::query()->where('name', self::SETTING)->value('value');
        if (! is_string($sealed) || $sealed === '') {
            return self::none();
        }
        try {
            $stored = json_decode(Crypt::decryptString($sealed), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new ManifestKeysUnreadable;
        }

        return self::checked($stored);
    }

    /** @return array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>} */
    private static function checked(mixed $stored): array
    {
        $keys = [];
        foreach (is_array($stored) && is_array($stored['keys'] ?? null) ? $stored['keys'] : [] as $fingerprint => $entry) {
            if (! is_array($entry) || ! is_string($entry['key'] ?? null)) {
                throw new ManifestKeysUnreadable;
            }
            $keys[(string) $fingerprint] = ['key' => $entry['key'], 'set_at' => is_string($entry['set_at'] ?? null) ? $entry['set_at'] : null];
        }
        $current = is_array($stored) && is_string($stored['current'] ?? null) ? $stored['current'] : null;

        return ['current' => isset($keys[(string) $current]) ? $current : null, 'keys' => $keys];
    }

    /** @param  array{current: ?string, keys: array<string, array{key: string, set_at: ?string}>}  $stored */
    private function keyOf(array $stored, string $fingerprint): ?ManifestKey
    {
        $entry = $stored['keys'][$fingerprint] ?? null;
        if ($entry === null) {
            return null;
        }
        try {
            $key = ManifestKey::fromBase64($entry['key']);
        } catch (\InvalidArgumentException) {
            throw new ManifestKeysUnreadable;
        }

        return hash_equals($key->fingerprint(), $fingerprint) ? $key : throw new ManifestKeysUnreadable;
    }

    /** @return array{current: null, keys: array{}} */
    private static function none(): array
    {
        return ['current' => null, 'keys' => []];
    }
}
