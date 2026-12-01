<?php

namespace App\Lib\Backup\Stored;

use App\Lib\Project\Create\CreateShape;
use App\Models\BackupContainer;
use App\System\Project\Backup\BackupTransfer;
use App\System\Project\Backup\Manifest\BackupManifest;
use App\System\UsernamePolicy;
use InvalidArgumentException;

/** Where a project's backup lives: `[<store prefix>/]<project>/<backup id>/` in a backup store, as every engine files it. */
final readonly class ProjectBackupLocation implements StoredLocation
{
    public const string KIND = 'backup';

    private const string BACKUP_ID = '/^[1-9][0-9]{0,17}$/D';

    public function __construct(
        public BackupContainer $container,
        public string $project,
        public int $backup,
    ) {}

    /** Null unless $project is a project name and $backup a backup id: nothing else is ever made into a key. */
    public static function named(BackupContainer $container, string $project, string $backup): ?self
    {
        return self::isValid($project, $backup) ? new self($container, $project, (int) $backup) : null;
    }

    public static function isValid(string $project, string $backup): bool
    {
        return UsernamePolicy::isWellFormed($project) && preg_match(self::BACKUP_ID, $backup) === 1;
    }

    public function prefix(): string
    {
        return BackupTransfer::prefix($this->container, $this->project, $this->backup);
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
        return "backup {$this->backup} of '{$this->project}'";
    }

    public function field(): string
    {
        return 'backup';
    }

    public function absence(): array
    {
        return ['code' => 'stored_backup_not_found', 'message' => "No backup {$this->backup} of '{$this->project}' with a manifest.json in this store."];
    }

    public function identity(): array
    {
        return ['project' => $this->project, 'backup' => $this->backup];
    }

    public function source(): array
    {
        return ['type' => CreateShape::SOURCE_BACKUP, 'container' => $this->container->id, ...$this->identity()];
    }

    public function keepsIdentity(): bool
    {
        return true;
    }

    /** The manifest of a template, or of another project or backup, was not written into this folder by any engine. */
    public function assertHolds(StoredManifest $manifest): void
    {
        if ($manifest->isTemplate()) {
            throw new InvalidArgumentException('The manifest describes a template, not a backup of a project.');
        }
        if ($manifest->username() !== $this->project || $manifest->backupId() !== $this->backup) {
            throw new InvalidArgumentException("The manifest describes backup {$manifest->backupId()} of '{$manifest->username()}', not this one.");
        }
    }
}
