<?php

namespace App\Lib\Backup\Stored;

use InvalidArgumentException;

/** A manifest.json written by a later engine, in a schema this one does not know. */
final class UnsupportedManifestVersion extends InvalidArgumentException {}
