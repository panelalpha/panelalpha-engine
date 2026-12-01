<?php

namespace App\Lib\Backup\Stored;

use App\Exceptions\ProblemException;
use App\Integrations\Storage\BackupStorage;
use App\Models\BackupContainer;
use App\System\Project\Backup\BackupTransfer;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\UsernamePolicy;

/**
 * The backups projects filed in a store, `[<store prefix>/]<project>/<backup id>/`, read from the store alone: the
 * engine that wrote one may be another engine, or gone. A folder without manifest.json, as backups were written before
 * manifests, is not one of them. Nothing here writes to the store.
 */
class ProjectBackupCatalog
{
    public function __construct(private readonly StoredBackups $stored) {}

    /**
     * Every backup with a manifest, by project and id; one whose manifest this engine does not take is listed with the
     * `error` that says why.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ProblemException 422 `project_name_invalid`, 502 for a store that cannot be read
     */
    public function list(BackupContainer $container, ?string $project = null): array
    {
        if ($project !== null && ! UsernamePolicy::isWellFormed($project)) {
            throw ProblemException::one('project', 'project_name_invalid', 'project is not a project name.');
        }
        $storage = $this->stored->storage($container);
        $backups = [];
        foreach ($this->folders($storage, $container, $project) as $name => $ids) {
            ksort($ids);
            foreach ($ids as $id => $objects) {
                $backups[] = $this->entry($storage, new ProjectBackupLocation($container, (string) $name, $id), $objects);
            }
        }

        return $backups;
    }

    /**
     * @throws ProblemException 404 `stored_backup_not_found` without a manifest, 422 `manifest_invalid` or `manifest_schema_unsupported`, 502 for a store that cannot be read
     */
    public function find(BackupContainer $container, string $project, string $backup, string $field = 'backup'): StoredBackup
    {
        $location = ProjectBackupLocation::named($container, $project, $backup);
        if ($location === null) {
            throw self::notFound($project, $backup, $field);
        }

        return $this->stored->find($location, $field);
    }

    /**
     * The folders that hold a manifest, read in one listing of the store or of one project's folder.
     *
     * @return array<string, array<int, array<string, int>>> project => backup id => the folder's files and their sizes
     */
    private function folders(BackupStorage $storage, BackupContainer $container, ?string $project): array
    {
        $root = BackupTransfer::credentialPrefix($container);
        $folders = [];
        foreach ($this->stored->listed($storage, $project === null ? $root : $root.$project.'/') as $key => $size) {
            $parts = str_starts_with($key, $root) ? explode('/', substr($key, strlen($root)), 3) : [];
            if (count($parts) === 3 && ProjectBackupLocation::isValid($parts[0], $parts[1])) {
                $folders[$parts[0]][(int) $parts[1]][$parts[2]] = $size;
            }
        }
        ksort($folders);

        return array_filter(array_map(
            static fn (array $ids): array => array_filter($ids, static fn (array $objects): bool => array_key_exists(BackupManifest::FILE, $objects)),
            $folders,
        ));
    }

    /**
     * @param  array<string, int>  $objects
     * @return array<string, mixed>
     */
    private function entry(BackupStorage $storage, ProjectBackupLocation $location, array $objects): array
    {
        try {
            return $this->stored->open($storage, $location, $objects, 'backup')->summary();
        } catch (ProblemException $e) {
            if ($e->status === StoredBackups::STATUS_STORE_UNREACHABLE) {
                throw $e;
            }

            return [
                ...$location->identity(),
                'created_at' => null,
                'kind' => null,
                'contents' => null,
                'size_bytes' => (int) array_sum($objects),
                'runtime' => null,
                'encryption' => null,
                'error' => $e->problems[0]['code'] ?? 'manifest_invalid',
            ];
        }
    }

    private static function notFound(string $project, string $backup, string $field): ProblemException
    {
        $e = ProblemException::one($field, 'stored_backup_not_found',
            "No backup '".mb_substr($backup, 0, 20)."' of '".mb_substr($project, 0, 40)."' with a manifest.json in this store.");
        $e->status = StoredBackups::STATUS_NOT_FOUND;

        return $e;
    }
}
