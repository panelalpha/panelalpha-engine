<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\ProblemException;
use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredBackups;
use App\Models\BackupContainer;
use App\System\Project\Backup\Manifest\BackupManifest;

/**
 * The templates in a backup store, read from the store alone: no row of this engine records one, so a template another
 * engine wrote is found the same way as one written here.
 */
class TemplateLibrary
{
    public const int STATUS_NOT_FOUND = StoredBackups::STATUS_NOT_FOUND;

    public const int STATUS_STORE_UNREACHABLE = StoredBackups::STATUS_STORE_UNREACHABLE;

    public function __construct(private readonly StoredBackups $stored) {}

    /** @throws ProblemException 502 `store_unreachable` for a store this engine cannot open */
    public function storage(BackupContainer $container): BackupStorage
    {
        return $this->stored->storage($container);
    }

    /**
     * @throws ProblemException 404 `template_not_found` without a manifest, 422 `manifest_invalid`, 502 for a store that cannot be read
     */
    public function find(BackupContainer $container, string $name, string $field = 'name'): StoredBackup
    {
        if (! TemplateName::isValid($name)) {
            throw self::notFound($name, $field);
        }

        return $this->stored->find(new TemplateLocation($container, $name), $field);
    }

    /** @throws ProblemException 409 `template_exists` when the name holds anything in the store, a half-written template too */
    public function assertFree(TemplateLocation $location, string $field = 'name'): void
    {
        if ($this->objects($this->storage($location->container), $location) !== []) {
            throw ProblemException::conflict($field, 'template_exists',
                "The store already holds a template named '{$location->name}'. Templates are never overwritten: pick "
                .'another name, or delete that template first.');
        }
    }

    /**
     * Every folder under the store's templates folder, by name, a folder without a manifest marked incomplete.
     *
     * @return list<array{name: string, complete: bool, size_bytes: int}>
     */
    public function list(BackupContainer $container): array
    {
        $folder = TemplateLocation::folder($container);
        $templates = [];
        foreach ($this->stored->listed($this->storage($container), $folder) as $key => $size) {
            [$name, $file] = array_pad(explode('/', substr($key, strlen($folder)), 2), 2, '');
            if (! TemplateName::isValid($name)) {
                continue;
            }
            $templates[$name] ??= ['name' => $name, 'complete' => false, 'size_bytes' => 0];
            $templates[$name]['size_bytes'] += $size;
            $templates[$name]['complete'] = $templates[$name]['complete'] || $file === BackupManifest::FILE;
        }
        ksort($templates);

        return array_values($templates);
    }

    /** @return array<string, int> the folder's files, each key relative to the folder => its size */
    public function objects(BackupStorage $storage, TemplateLocation $location): array
    {
        return $this->stored->objects($storage, $location);
    }

    private static function notFound(string $name, string $field): ProblemException
    {
        $e = ProblemException::one($field, 'template_not_found', "No template named '".mb_substr($name, 0, 80)."' in this store.");
        $e->status = self::STATUS_NOT_FOUND;

        return $e;
    }
}
