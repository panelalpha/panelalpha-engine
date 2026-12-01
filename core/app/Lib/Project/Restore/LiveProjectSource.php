<?php

namespace App\Lib\Project\Restore;

use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Dind\AppDatabase;
use App\System\Projects;
use App\System\Services\Mysql\DatabaseCopyResult;

/** A project that still exists, read from its row and asked of the MySQL server as it is now. */
final readonly class LiveProjectSource implements RestoreSource
{
    public function __construct(
        private System $system,
        private User $project,
    ) {}

    public static function of(User $project): self
    {
        return new self(app(System::class), $project);
    }

    public function username(): string
    {
        return $this->project->username;
    }

    public function runsInContainers(): bool
    {
        return Projects::isDind($this->project);
    }

    /** A container project whenever it runs in containers, whatever its template says. */
    public function template(): ?string
    {
        $template = $this->runsInContainers() ? 'dind' : $this->project->getTemplate();

        return $template === null || $template === '' ? null : $template;
    }

    public function mysqlPrefix(): string
    {
        return $this->project->getMysqlPrefix();
    }

    public function databases(): array
    {
        return $this->project->mysqlDatabases()->pluck('database')->map(strval(...))->all();
    }

    public function mysqlUsers(): array
    {
        return $this->project->mysqlUsers()->pluck('user')->map(strval(...))->all();
    }

    public function grantsOf(string $user): array
    {
        return $this->system->mysql()->privileges()->showPrivileges($user);
    }

    public function nativePasswordHash(string $user): ?string
    {
        return $this->system->mysql()->users()->nativePasswordHash($user);
    }

    public function ownsAppDatabase(): bool
    {
        return AppDatabase::isOwnedBy($this->project);
    }

    public function deploySnapshot(): array
    {
        return User::copiedDeploySnapshot($this->project->getDetails());
    }

    public function restoreBackupInto(BackupRecord $record, Project $target): void
    {
        $this->system->project($this->project)->backup($record)->restoreInto($target);
    }

    public function repointCopiedFiles(Project $target): void
    {
        $target->repointCopiedRunFile($this->project);
        $target->adoptCopiedEnvVars($this->project);
        $target->adoptCopiedAppCredentials($this->project);
        $target->repointCopiedAppFiles($this->project);
    }

    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void
    {
        $this->system->projects()->serveRestoredSite($this->project, $target, $databases);
    }

    /** A copy of a backup is complete once it serves its domain. */
    public function settle(Project $target): void {}
}
