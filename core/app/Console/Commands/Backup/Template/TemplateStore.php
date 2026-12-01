<?php

namespace App\Console\Commands\Backup\Template;

use App\Exceptions\NotFoundException;
use App\Models\BackupContainer;

/** The backup store a template command names with --container, else the host's default one. */
trait TemplateStore
{
    private function storeOrFail(): BackupContainer
    {
        $named = $this->option('container');
        if (is_string($named) && trim($named) !== '') {
            return BackupContainer::findByIdOrName(trim($named))
                ?? throw new NotFoundException("Backup container '{$named}' not found.", BackupContainer::class);
        }

        return BackupContainer::defaultContainer()
            ?? throw new NotFoundException('Name a backup container with --container: this host has no default one.', BackupContainer::class);
    }

    /** @param  array{cipher: string, key_fingerprint: string, readable: bool}|null  $encryption */
    private static function secrets(?array $encryption): string
    {
        if ($encryption === null) {
            return 'plain';
        }

        return "sealed with backup key {$encryption['key_fingerprint']}, ".($encryption['readable'] ? 'which this engine holds' : 'which this engine does not hold');
    }

    private static function bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / (1024 * 1024), 1).' MB';
    }
}
