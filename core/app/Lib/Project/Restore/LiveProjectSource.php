<?php

namespace App\Lib\Project\Restore;

use App\Exceptions\ProblemException;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Backup\Stored\StoredProject;
use App\Lib\Project\ProjectRestore;
use App\Lib\Task\CodedFailure;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\CopiedFrom;
use App\System\Project\Dind\CopiedFromProject;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\SiteProtectionCopy;
use App\System\Projects;
use App\System\Services\Mysql\DatabaseCopyResult;

/** A project that still exists, as its backup's manifest recorded it; a backup without one reads it as it is now. */
final readonly class LiveProjectSource implements RestoreSource
{
    /** @param  ?StoredManifest  $backedUp  the backup's manifest; null for a backup read from the project as it is now */
    public function __construct(
        private System $system,
        private User $project,
        private ?StoredManifest $backedUp = null,
    ) {}

    /**
     * @throws ProblemException 409 `backup_key_mismatch` for a manifest whose secret values this engine cannot open, and as {@see BackedUpManifest::of()}
     */
    public static function of(User $project, BackupRecord $record, ?System $system = null): self
    {
        $backedUp = BackedUpManifest::inRequest()->of($record);
        $backedUp?->assertReadable(BackedUpManifest::FIELD);

        return self::reading($project, $backedUp, $system);
    }

    /**
     * {@see of()} for a queued restore, which a backup key removed since fails with its code.
     *
     * @throws CodedFailure `backup_key_mismatch`
     * @throws ProblemException as {@see BackedUpManifest::of()}
     */
    public static function queued(User $project, BackupRecord $record, ?System $system = null): self
    {
        $backedUp = BackedUpManifest::make()->of($record);
        $unreadable = $backedUp?->keyFailure();
        if ($unreadable !== null) {
            throw $unreadable;
        }

        return self::reading($project, $backedUp, $system);
    }

    private static function reading(User $project, ?StoredBackup $backedUp, ?System $system): self
    {
        return new self($system ?? app(System::class), $project, $backedUp?->manifest);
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
        return $this->backedUp?->databases()
            ?? $this->project->mysqlDatabases()->pluck('database')->map(strval(...))->all();
    }

    public function mysqlUsers(): array
    {
        return $this->backedUp?->mysqlUsers()
            ?? $this->project->mysqlUsers()->pluck('user')->map(strval(...))->all();
    }

    public function grantsOf(string $user): array
    {
        return $this->backedUp?->grantsOf($user) ?? $this->system->mysql()->privileges()->showPrivileges($user);
    }

    public function nativePasswordHash(string $user): ?string
    {
        return $this->backedUp === null
            ? $this->system->mysql()->users()->nativePasswordHash($user)
            : $this->backedUp->nativePasswordHashOf($user);
    }

    public function ownsAppDatabase(): bool
    {
        return $this->backedUp === null ? AppDatabase::isOwnedBy($this->project) : $this->backedUp->appDatabase() !== null;
    }

    public function deploySnapshot(): array
    {
        return $this->backedUp?->deploySnapshot() ?? User::copiedDeploySnapshot($this->project->getDetails());
    }

    /** As the backup recorded them; a backup without a manifest takes the project's as they are now. */
    public function siteProtection(): array
    {
        return $this->backedUp === null
            ? SiteProtectionCopy::fromDetails($this->project->getDetails())
            : SiteProtectionCopy::fromManifestAccess($this->backedUp->access());
    }

    /** As the backup recorded it; a backup without a manifest takes the project's as it is now. */
    public function secretsDetails(string $username): array
    {
        $salt = AccountSecrets::saltIn($this->backedUp?->environment() ?? $this->project->getDetails());

        return AccountSecrets::restoredDetails($username, $this->username(), $salt);
    }

    /** A container's ~/.panelalpha follows: the backup's, else this account's own for a backup taken before backups held it. */
    public function restoreBackupInto(BackupRecord $record, Project $target, ?callable $log = null): void
    {
        $source = $this->system->project($this->project);
        $backup = $source->backup($record);
        if ($log !== null) {
            $backup->reportingSteps(\Closure::fromCallable($log));
        }
        $backup->restoreInto($target);
        if (! $this->runsInContainers()) {
            return;
        }
        ProjectRestore::assertRestored($target->model());
        if (! $target->restoreAccountConfig($record) && $record->predatesAccountConfig()) {
            $target->copyAccountConfigFrom($source);
        }
    }

    public function repointCopiedFiles(Project $target): void
    {
        $source = $this->copiedFrom();
        $target->repointRunFileCopiedFrom($source);
        $target->adoptEnvVarsCopiedFrom($source);
        $target->adoptAppCredentialsCopiedFrom($source);
        $target->repointAppFilesCopiedFrom($source);
    }

    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void
    {
        if ($this->backedUp === null) {
            $this->system->projects()->serveRestoredSite($this->project, $target, $databases);

            return;
        }
        $this->system->projects()->serveSiteCopiedFrom((new StoredProject($this->backedUp))->site(), $target, $databases);
    }

    /** A container WordPress came back naming the addresses it was backed up on, and is made to answer as $target's. */
    public function settle(Project $target): void
    {
        if ($target->runsInDind()) {
            $this->system->projects()->pointRestoredContainerSiteAtItself($target->model(), $this->hosts());
        }
    }

    private function copiedFrom(): CopiedFrom
    {
        return $this->backedUp === null ? new CopiedFromProject($this->project) : new StoredProject($this->backedUp);
    }

    /** @return list<string> the domains it answered on when it was backed up, then the one it answers on now */
    private function hosts(): array
    {
        $hosts = [$this->backedUp?->domain(), $this->backedUp?->mainDomain(), (string) $this->project->domain];

        return array_values(array_unique(array_filter($hosts, static fn (?string $host): bool => $host !== null && $host !== '')));
    }
}
