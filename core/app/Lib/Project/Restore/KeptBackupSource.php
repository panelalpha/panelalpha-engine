<?php

namespace App\Lib\Project\Restore;

use App\Exceptions\ProblemException;
use App\Lib\Backup\DeletedProject;
use App\Lib\Backup\Stored\StoredProject;
use App\Lib\Project\ProjectRestore;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\SiteProtectionCopy;
use App\System\Services\Mysql\DatabaseCopyResult;
use Illuminate\Contracts\Encryption\DecryptException;

/** A project deleted with `keep_backups`, read from what its kept backup recorded of it, never from the MySQL server. */
final readonly class KeptBackupSource implements RestoreSource
{
    private const string NATIVE_PASSWORD = 'mysql_native_password';

    /** @param  array<string, string>  $passwordHashes  MySQL user => the hash its plugin kept */
    private function __construct(
        private System $system,
        private DeletedProject $project,
        private array $passwordHashes,
        private BackupRecord $record,
    ) {}

    /**
     * @throws ProblemException 409 for a backup that is not a readable record of a deleted project, or that a new project cannot start from
     */
    public static function of(BackupRecord $record, ?System $system = null): self
    {
        if ($record->user_id !== null) {
            throw ProblemException::conflict('backup', 'backup_not_kept', 'This backup belongs to a project that still exists.');
        }

        $project = DeletedProject::of($record);
        self::assertAccountConfigKept($record, $project);

        return new self($system ?? app(System::class), $project, self::passwordHashes($record), $record);
    }

    public function username(): string
    {
        return $this->project->username();
    }

    public function runsInContainers(): bool
    {
        return $this->project->runsInContainers();
    }

    public function template(): ?string
    {
        return $this->project->template();
    }

    public function mysqlPrefix(): string
    {
        return $this->project->mysqlPrefix();
    }

    public function databases(): array
    {
        return $this->project->databases();
    }

    public function mysqlUsers(): array
    {
        return $this->project->mysqlUsers();
    }

    public function grantsOf(string $user): array
    {
        return $this->project->grantsOf($user);
    }

    public function nativePasswordHash(string $user): ?string
    {
        return $this->project->pluginOf($user) === self::NATIVE_PASSWORD ? ($this->passwordHashes[$user] ?? null) : null;
    }

    public function ownsAppDatabase(): bool
    {
        return $this->project->ownsAppDatabase();
    }

    public function deploySnapshot(): array
    {
        return $this->project->deploySnapshot();
    }

    /** As the deleted project's record holds them. */
    public function siteProtection(): array
    {
        return SiteProtectionCopy::fromDetails($this->project->details());
    }

    /** The deleted project's salt, as its record holds it. */
    public function secretsDetails(string $username): array
    {
        return AccountSecrets::restoredDetails($username, $this->username(), AccountSecrets::saltIn($this->project->details()));
    }

    /** A container's ~/.panelalpha follows a restore that went through, from the backup alone. */
    public function restoreBackupInto(BackupRecord $record, Project $target, ?callable $log = null): void
    {
        $backup = $target->keptBackup($record, $this->mysqlPrefix());
        if ($log !== null) {
            $backup->reportingSteps(\Closure::fromCallable($log));
        }
        $backup->restore();
        if (! $this->runsInContainers()) {
            return;
        }
        ProjectRestore::assertRestored($target->model());
        $target->restoreAccountConfig($record);
    }

    public function repointCopiedFiles(Project $target): void
    {
        $target->repointRunFileCopiedFrom($this->project);
        $target->adoptEnvVarsCopiedFrom($this->project);
        $target->adoptAppCredentialsCopiedFrom($this->project);
        $target->repointAppFilesCopiedFrom($this->project);
    }

    /**
     * The restored files are laid out as the backup's manifest names the site; the record of the deleted project names
     * it as it was at the delete, after a main domain switch or a document root change since the backup.
     */
    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void
    {
        $backedUp = BackedUpManifest::make()->of($this->record)?->manifest;
        $site = $backedUp !== null
            ? (new StoredProject($backedUp))->site()
            : $this->project->site($this->system->projectHomeDirPath($this->username()));
        $this->system->projects()->serveSiteCopiedFrom($site, $target, $databases);
    }

    /** A container WordPress came back naming the addresses it was backed up on, and is made to answer as $target's. */
    public function settle(Project $target): void
    {
        if ($target->runsInDind()) {
            $this->system->projects()->pointRestoredContainerSiteAtItself($target->model(), [$this->project->domain()]);
        }
    }

    /** @throws ProblemException 409 for a container backup taken before backups held ~/.panelalpha, gone with the account */
    private static function assertAccountConfigKept(BackupRecord $record, DeletedProject $project): void
    {
        $record->loadMissing('items');
        if (! $project->runsInContainers() || ! $record->predatesAccountConfig()) {
            return;
        }

        throw ProblemException::conflict(
            'backup',
            'backup_without_account_config',
            'This backup was taken before backups held a container project\'s ~/.panelalpha, where an application '
                .'keeps the settings it starts with. The project is deleted, so nothing holds them any more, and the '
                .'backup cannot be restored into a new project.',
        );
    }

    /**
     * Sealed with the APP_KEY the project was deleted under, so a changed one refuses the restore.
     *
     * @return array<string, string>
     *
     * @throws ProblemException
     */
    private static function passwordHashes(BackupRecord $record): array
    {
        try {
            $hashes = $record->getAttribute('mysql_password_hashes');
        } catch (DecryptException) {
            throw ProblemException::conflict(
                'backup',
                'backup_project_record_unreadable',
                'The MySQL password hashes kept with this backup cannot be decrypted: the engine\'s APP_KEY changed '
                    .'since the project was deleted.',
            );
        }

        return is_array($hashes) ? array_map(strval(...), $hashes) : [];
    }
}
