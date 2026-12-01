<?php

namespace App\Lib\Backup\Template;

use App\Lib\Backup\Stored\StoredLocation;
use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Project\Create\CreateShape;
use App\Models\BackupContainer;
use App\System\Project\Backup\BackupTransfer;
use App\System\Project\Backup\Manifest\BackupManifest;

/** Where a template lives: `[<store prefix>/]templates/<name>/` in a backup store. */
final readonly class TemplateLocation implements StoredLocation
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

    public function label(): string
    {
        return "template '{$this->name}'";
    }

    public function field(): string
    {
        return 'name';
    }

    public function absence(): array
    {
        return ['code' => 'template_not_found', 'message' => "No template named '{$this->name}' in this store."];
    }

    public function identity(): array
    {
        return ['name' => $this->name];
    }

    public function source(): array
    {
        return ['type' => CreateShape::SOURCE_TEMPLATE, 'container' => $this->container->id, ...$this->identity()];
    }

    public function keepsIdentity(): bool
    {
        return false;
    }

    public function assertHolds(StoredManifest $manifest): void
    {
        $manifest->assertTemplate();
    }
}
