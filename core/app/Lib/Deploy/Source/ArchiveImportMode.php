<?php

namespace App\Lib\Deploy\Source;

/**
 * How an archive deploy writes into ~/project: replace leaves only what the archive carries, overwrite writes the
 * archive's files over what is there and removes nothing.
 */
enum ArchiveImportMode: string
{
    case Replace = 'replace';
    case Overwrite = 'overwrite';

    /** A job queued before the choice existed carries none, and replaces as it did then. */
    public static function orReplace(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Replace;
    }
}
