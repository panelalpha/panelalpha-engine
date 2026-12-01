<?php

namespace App\Lib\Backup\ManifestKey;

use RuntimeException;

/** The stored backup keys do not open with this engine's APP_KEY: it changed since they were set. */
final class ManifestKeysUnreadable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The backup key this engine stores cannot be read with its APP_KEY, which changed since the key was set. '
            .'Set the backup key again before a backup or a template is written.');
    }
}
