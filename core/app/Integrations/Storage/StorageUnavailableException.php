<?php

namespace App\Integrations\Storage;

use RuntimeException;

/**
 * The store did not answer for an object, which may well be there: a refused or timed-out connection, or an error of
 * the store itself. Told apart from a missing object, which a caller reports as gone.
 */
final class StorageUnavailableException extends RuntimeException
{
    public const CODE = 'backup_storage_unavailable';

    public static function reading(string $key, \Throwable $cause): self
    {
        return new self("The backup storage could not be read for {$key}: ".StorageFailure::reason($cause), 0, $cause);
    }
}
