<?php

namespace App\Lib\Backup\Stored;

use App\Models\BackupContainer;
use InvalidArgumentException;

/**
 * A folder of a backup store that holds a backup with its manifest.json: a named template, or a backup a project
 * filed under its own name. Whichever engine wrote it, it is read from the store alone.
 */
interface StoredLocation
{
    public BackupContainer $container { get; }

    /** The folder's key prefix in the store, with a trailing slash. */
    public function prefix(): string;

    public function key(string $file): string;

    public function manifestKey(): string;

    /** How a message names it, as `template 'shop'` or `backup 12 of 'shop'`. */
    public function label(): string;

    /** The key of a `source` that names it last: `name` or `backup`. */
    public function field(): string;

    /** @return array{code: string, message: string} what a request for a folder without a manifest is answered */
    public function absence(): array;

    /** @return array<string, int|string> what names it within its store */
    public function identity(): array;

    /** @return array<string, int|string> the `source` a project made from it records: its type, store and identity */
    public function source(): array;

    /** Whether a project made from it is the same site coming back, which keeps its WordPress users, keys and salts. */
    public function keepsIdentity(): bool;

    /** @throws InvalidArgumentException for a manifest that does not belong in this folder */
    public function assertHolds(StoredManifest $manifest): void;
}
