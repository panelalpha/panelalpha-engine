<?php

namespace App\Lib\Backup\Template;

use App\Models\BackupContainer;
use App\System\Project\Backup\BackupTransfer;
use App\System\Project\Backup\Manifest\BackupManifest;

/** Where a template lives: `[<store prefix>/]templates/<name>/` in a backup store. */
final readonly class TemplateLocation
{
    public const string FOLDER = 'templates';

    public function __construct(
        public BackupContainer $container,
        public string $name,
    ) {}

    /** The folder every template of $container is in. */
    public static function folder(BackupContainer $container): string
    {
        return BackupTransfer::credentialPrefix($container).self::FOLDER.'/';
    }

    public function prefix(): string
    {
        return self::folder($this->container).$this->name.'/';
    }

    public function key(string $file): string
    {
        return $this->prefix().$file;
    }

    public function manifestKey(): string
    {
        return $this->key(BackupManifest::FILE);
    }
}
