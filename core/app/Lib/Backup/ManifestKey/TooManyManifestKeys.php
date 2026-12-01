<?php

namespace App\Lib\Backup\ManifestKey;

use RuntimeException;

/** The engine already holds as many backup keys as it keeps; an earlier one is removed before another is set. */
final class TooManyManifestKeys extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This engine already holds '.ManifestKeyring::MAX_KEYS.' backup keys. Remove an earlier one first.');
    }
}
