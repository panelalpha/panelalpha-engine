<?php

namespace App\Http\Requests;

use App\Lib\Deploy\Source\ArchiveImportMode;
use Illuminate\Validation\ValidationException;

/**
 * The `mode` field of a deploy that imports an archive: `replace` (the default) or `overwrite`.
 */
final class ArchiveModeInput
{
    public const FIELD = 'mode';

    /**
     * The mode an archive deploy imports with, null when the deploy imports no archive.
     *
     * @throws ValidationException a mode that is neither, or one sent with no archive to import
     */
    public static function parse(mixed $raw, bool $importsArchive): ?ArchiveImportMode
    {
        $sent = $raw !== null && $raw !== '';
        if ($sent && ! $importsArchive) {
            throw ValidationException::withMessages([
                self::FIELD => self::FIELD.' applies only to a deploy that imports an archive: send zip_path with it.',
            ]);
        }
        if (! $importsArchive) {
            return null;
        }
        if (! $sent) {
            return ArchiveImportMode::Replace;
        }
        $mode = is_string($raw) ? ArchiveImportMode::tryFrom($raw) : null;
        if ($mode === null) {
            throw ValidationException::withMessages([
                self::FIELD => self::FIELD.' must be replace or overwrite.',
            ]);
        }

        return $mode;
    }
}
