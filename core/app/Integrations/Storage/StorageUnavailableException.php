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
        return new self("The backup storage could not be read for {$key}: ".self::reason($cause), 0, $cause);
    }

    /** The innermost failure, which names what went wrong, on one line. */
    private static function reason(\Throwable $e): string
    {
        while ($e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }
        $message = trim(strtok($e->getMessage(), "\n") ?: '');
        if (preg_match('/cURL error \d+:[^(]*/', $message, $match) === 1) {
            return rtrim(trim($match[0]), '.').'.';
        }

        return $message === '' ? class_basename($e).'.' : rtrim(mb_strimwidth($message, 0, 300, '…'), '.').'.';
    }
}
