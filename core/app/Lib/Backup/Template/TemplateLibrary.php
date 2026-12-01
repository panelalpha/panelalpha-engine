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
     * Every folder under the store's templates folder, by name, a folder without a manifest marked incomplete. Each
     * manifest there is read once, for how its secret values are sealed; one this engine does not take is listed with
     * the `error` that says why.
     *
     * @return list<array{name: string, complete: bool, size_bytes: int, encryption: array{cipher: string, key_fingerprint: string, readable: bool}|null, error?: string}>
     *
     * @throws ProblemException 502 `store_unreachable` for a store that cannot be read
     */
    public function list(BackupContainer $container): array
    {
        $storage = $this->storage($container);
        $templates = [];
        foreach ($this->folders($storage, $container) as $name => $objects) {
            $templates[] = $this->entry($storage, new TemplateLocation($container, $name), $objects);
        }

        return $templates;
    }

    /** @return array<string, array<string, int>> template name => the folder's files and their sizes, in one listing of the store */
    private function folders(BackupStorage $storage, BackupContainer $container): array
    {
        $folder = TemplateLocation::folder($container);
        $folders = [];
        foreach ($this->stored->listed($storage, $folder) as $key => $size) {
            [$name, $file] = array_pad(explode('/', substr($key, strlen($folder)), 2), 2, '');
            if (TemplateName::isValid($name)) {
                $folders[$name][$file] = $size;
            }
        }
        ksort($folders);

        return $folders;
    }

    /**
     * @param  array<string, int>  $objects
     * @return array{name: string, complete: bool, size_bytes: int, encryption: array{cipher: string, key_fingerprint: string, readable: bool}|null, error?: string}
     */
    private function entry(BackupStorage $storage, TemplateLocation $location, array $objects): array
    {
        $complete = array_key_exists(BackupManifest::FILE, $objects);
        $entry = ['name' => $location->name, 'complete' => $complete, 'size_bytes' => (int) array_sum($objects), 'encryption' => null];
        if (! $complete) {
            return $entry;
        }
        try {
            return [...$entry, 'encryption' => $this->stored->manifest($storage, $location, 'name')->encryption()];
        } catch (ProblemException $e) {
            if ($e->status === self::STATUS_STORE_UNREACHABLE) {
                throw $e;
            }

            return [...$entry, 'error' => $e->problems[0]['code'] ?? 'manifest_invalid'];
        }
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
