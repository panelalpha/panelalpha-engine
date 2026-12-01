<?php

namespace App\Lib\Project\Restore;

use App\Exceptions\ProblemException;
use App\Lib\Backup\DeletedProject;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System;
use App\System\Project;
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
    ) {}

    /**
     * @throws ProblemException 409 for a backup that is not a readable record of a deleted project
     */
    public static function of(BackupRecord $record, ?System $system = null): self
    {
        if ($record->user_id !== null) {
            throw ProblemException::conflict('backup', 'backup_not_kept', 'This backup belongs to a project that still exists.');
        }

        return new self($system ?? app(System::class), DeletedProject::of($record), self::passwordHashes($record));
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

    public function restoreBackupInto(BackupRecord $record, Project $target): void
    {
        $target->keptBackup($record, $this->mysqlPrefix())->restore();
    }

    public function repointCopiedFiles(Project $target): void
    {
        $target->repointRunFileCopiedFrom($this->project);
        $target->adoptEnvVarsCopiedFrom($this->project);
        $target->adoptAppCredentialsCopiedFrom($this->project);
        $target->repointAppFilesCopiedFrom($this->project);
    }

    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void
    {
        $site = $this->project->site($this->system->projectHomeDirPath($this->username()));
        $this->system->projects()->serveSiteCopiedFrom($site, $target, $databases);
    }

    /** A copy of a backup is complete once it serves its domain. */
    public function settle(Project $target): void {}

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
