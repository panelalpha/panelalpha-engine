<?php

namespace App\Lib\Deploy\Platform\AppConfig;

use App\Lib\Deploy\Platform\ManifestException;

/**
 * `resources:` of an app config: what the application needs from its project, measured by whoever wrote the recipe.
 * Read by inspect, so a caller can size a project before anything is built; the deploy does not act on it.
 */
final class AppResources
{
    public const KEY = 'resources';

    public const MEMORY_MB = 'memory_mb';

    private const KEYS = [self::MEMORY_MB];

    private function __construct(public readonly ?int $memoryMb) {}

    /**
     * Null when the file has no `resources:`, or one with no value.
     *
     * @param  array<string, mixed>  $raw
     *
     * @throws ManifestException
     */
    public static function read(array $raw, string $subject): ?self
    {
        $declared = $raw[self::KEY] ?? null;
        if ($declared === null) {
            return null;
        }

        $where = $subject.": '".self::KEY."'";
        if (! is_array($declared) || ($declared !== [] && array_is_list($declared))) {
            throw new ManifestException($where.' must be a mapping such as {'.self::MEMORY_MB.': 2048}');
        }
        $unknown = array_diff(array_keys($declared), self::KEYS);
        if ($unknown !== []) {
            throw new ManifestException($where.': unknown key(s) '.implode(', ', $unknown).'; expected '.implode(', ', self::KEYS));
        }

        return new self(self::megabytes($declared[self::MEMORY_MB] ?? null, $where.'.'.self::MEMORY_MB));
    }

    private static function megabytes(mixed $value, string $where): ?int
    {
        if ($value !== null && (! is_int($value) || $value < 1)) {
            throw new ManifestException($where.' must be a whole number of MB, 1 or more');
        }

        return $value;
    }
}
