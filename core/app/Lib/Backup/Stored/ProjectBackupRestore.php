<?php

namespace App\Lib\Backup\Stored;

use App\Exceptions\ProblemException;
use App\Lib\Backup\Template\TemplateRestore;
use App\Lib\Project\NewProjectInput;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;

/**
 * A project made or filled from a backup another engine, or this one, filed in a store: the client's own site coming
 * back, on the server that wrote it or on a new one. It is restored as a template is ({@see TemplateRestore}), through
 * a record that is never saved, so no backup row of this engine is read or changed; its WordPress keeps its users, keys
 * and salts, and no administrator is set.
 */
class ProjectBackupRestore
{
    private const string FIELD = 'source.backup';

    public function __construct(
        private readonly ProjectBackupCatalog $catalog,
        private readonly TemplateRestore $restore,
    ) {}

    /**
     * The backup a `backup` source names, refused unless a project can be made from it.
     *
     * @throws ProblemException 422 naming `source.container` or `source.backup`, 409 `backup_key_mismatch`
     */
    public function resolve(?string $container, ?string $project, ?string $backup): StoredBackup
    {
        $store = BackupContainer::findByIdOrName((string) $container)
            ?? throw ProblemException::one('source.container', 'container_not_found', 'Backup container not found');
        try {
            $stored = $this->catalog->find($store, (string) $project, (string) $backup, self::FIELD);
        } catch (ProblemException $e) {
            throw TemplateRestore::asRefusal($e);
        }
        self::assertRestorable($stored);

        return $stored;
    }

    public function queueProject(StoredBackup $stored, NewProjectInput $input): Task
    {
        return $this->restore->queueProject($stored, null, $input);
    }

    /** @throws ProblemException 422 `source_kind_mismatch`, 409 `project_not_empty`, `project_not_eligible` or `database_exists` */
    public function queueFill(User $target, StoredBackup $stored): Task
    {
        return $this->restore->queueFill($target, $stored, null);
    }

    /**
     * The same fill for a caller that waits for it, like the CLI, put back to empty when it fails.
     *
     * @throws ProblemException as {@see queueFill()}
     */
    public function fillNow(User $target, StoredBackup $stored): void
    {
        $this->restore->fillNow($target, $stored, null);
    }

    /** @throws ProblemException 409 `backup_key_mismatch`; 422 `backup_not_whole`, `manifest_incomplete` or `backup_items_missing` */
    public static function assertRestorable(StoredBackup $stored): void
    {
        $stored->assertReadable(self::FIELD);
        $refusal = $stored->refusal();
        if ($refusal !== null) {
            throw ProblemException::one(self::FIELD, $refusal['code'], $refusal['message']);
        }
    }
}
