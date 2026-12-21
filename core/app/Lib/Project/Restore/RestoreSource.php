<?php

namespace App\Lib\Project\Restore;

use App\Models\Backup as BackupRecord;
use App\Models\User;
use App\System\Project;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\SiteProtectionCopy;
use App\System\Services\Mysql\DatabaseCopyResult;

/** The project a backup restored into a new project was taken of: everything restore-into reads of it. */
interface RestoreSource
{
    /** The name the project had, which the restore's task records. */
    public function username(): string;

    /** Whether it ran in containers; a project restored from it does too. */
    public function runsInContainers(): bool;

    /** The template a project restored from it is created with, null for the default one. */
    public function template(): ?string;

    public function mysqlPrefix(): string;

    /** @return list<string> the MySQL databases it owned */
    public function databases(): array;

    /** @return list<string> its MySQL users */
    public function mysqlUsers(): array;

    /** @return array<string, string> database => privileges, as SHOW GRANTS lists them for $user */
    public function grantsOf(string $user): array;

    /** The mysql_native_password hash $user signs in with, null when it signs in any other way. */
    public function nativePasswordHash(string $user): ?string;

    /** Whether a deploy gave it its application database. */
    public function ownsAppDatabase(): bool;

    /** @return array<string, mixed> the frozen deploy fields a project restored from it starts from */
    public function deploySnapshot(): array;

    /**
     * The site password and IP rules the new project takes, as details ({@see SiteProtectionCopy}): a restored copy of a
     * protected site must not come back public.
     *
     * @return array<string, mixed>
     */
    public function siteProtection(): array;

    /**
     * What a project restored from it under $username takes for its generated secrets, as details
     * ({@see AccountSecrets::restoredDetails()}): a project brought back keeps what its application encrypted.
     *
     * @return array<string, ?string>
     */
    public function secretsDetails(string $username): array;

    /**
     * The backup's items restored into $target, its databases under $target's prefix.
     *
     * @param  (callable(string): void)|null  $log  each step of the restore and its result
     */
    public function restoreBackupInto(BackupRecord $record, Project $target, ?callable $log = null): void;

    /** What the restored container files name of it, its run file, environment, login and database password, made $target's. */
    public function repointCopiedFiles(Project $target): void;

    /** A PHP hosting copy's site served from $target's own domain, its WordPress pointed at $databases. */
    public function serveRestoredSite(User $target, DatabaseCopyResult $databases): void;

    /** What is left to change once $target is started and serves its domain. */
    public function settle(Project $target): void;
}
